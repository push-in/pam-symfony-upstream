<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Runtime\Tests;

require_once __DIR__.'/pam-function-mock.php';
require_once __DIR__.'/Fixtures/gc-function-mock.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Runtime\Runner\PamWorkerRunner;

class PamWorkerRunnerTest extends TestCase
{
    public static int $requests = 1;
    public static bool $handlingRequest = false;
    public static int $completedRequests = 0;
    public static ?array $reportedExceptions = null;
    public static array $options = [];

    private array $server;

    protected function setUp(): void
    {
        $this->server = $_SERVER;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        self::$requests = 1;
        self::$completedRequests = 0;
        self::$reportedExceptions = null;
        self::$options = [];
        FrankenPhpWorkerRunnerTest::$gcStatus = null;
        FrankenPhpWorkerRunnerTest::$gcCollections = 0;
    }

    public function testRun()
    {
        $application = $this->createMock(TestAppInterface::class);
        $application
            ->expects($this->once())
            ->method('handle')
            ->willReturnCallback(function (Request $request): Response {
                $this->assertSame('bar', $request->server->get('FOO'));
                $this->assertSame('web=1&worker=1', $request->server->get('APP_RUNTIME_MODE'));

                return new Response();
            });
        $application->expects($this->once())->method('terminate');

        $_SERVER['FOO'] = 'bar';

        $this->assertSame(0, (new PamWorkerRunner($application, 500))->run());
        $this->assertSame([['maxRequests' => 500]], self::$options);
    }

    public function testRunWithResponse()
    {
        $response = $this->createMock(Response::class);
        $response->expects($this->once())->method('send');

        $this->assertSame(0, (new PamWorkerRunner($response, 500))->run());
    }

    #[DataProvider('provideLoopMax')]
    public function testLoopMaxIsTheRequestLimitOfTheWorker(int $loopMax, int $maxRequests)
    {
        $application = $this->createStub(HttpKernelInterface::class);
        $application->method('handle')->willReturn(new Response());

        $this->assertSame(0, (new PamWorkerRunner($application, $loopMax))->run());
        $this->assertSame([['maxRequests' => $maxRequests]], self::$options);
    }

    public static function provideLoopMax(): iterable
    {
        yield 'limit' => [500, 500];
        yield 'one request' => [1, 1];
        yield 'zero never restarts' => [0, 0];
        yield 'negative never restarts' => [-1, 0];
    }

    public function testKernelBootsBeforeTheFirstRequestAndAfterEachResponse()
    {
        $calls = [];
        $kernel = $this->createStub(TestKernelInterface::class);
        $kernel->method('boot')->willReturnCallback(static function () use (&$calls) {
            $calls[] = 'boot';
        });
        $kernel->method('handle')->willReturnCallback(static function () use (&$calls): Response {
            $calls[] = 'handle';

            return new Response();
        });
        $kernel->method('terminate')->willReturnCallback(static function () use (&$calls) {
            $calls[] = 'terminate';
        });
        self::$requests = 2;

        $this->assertSame(0, (new PamWorkerRunner($kernel, 500))->run());
        $this->assertSame(['boot', 'handle', 'terminate', 'boot', 'handle', 'terminate', 'boot'], $calls);
    }

    public function testKernelBootsWithTheRuntimeMode()
    {
        $modes = [];
        $kernel = $this->createStub(TestKernelInterface::class);
        $kernel->method('boot')->willReturnCallback(static function () use (&$modes) {
            $modes[] = $_SERVER['APP_RUNTIME_MODE'] ?? null;
            // PAM replaces $_SERVER with the variables of each request
            unset($_SERVER['APP_RUNTIME_MODE']);
        });
        $kernel->method('handle')->willReturn(new Response());

        $this->assertSame(0, (new PamWorkerRunner($kernel, 500))->run());
        $this->assertSame(['web=1&worker=1', 'web=1&worker=1'], $modes);
    }

    public function testKernelBootFailureStopsTheWorkerBeforeHandlingRequests()
    {
        $exception = new \LogicException('Boot failed');
        $kernel = $this->createMock(TestKernelInterface::class);
        $kernel->method('isDebug')->willReturn(false);
        $kernel->expects($this->once())->method('boot')->willThrowException($exception);
        $kernel->expects($this->never())->method('handle');

        try {
            (new PamWorkerRunner($kernel, 500))->run();
            $this->fail('The boot failure must be thrown.');
        } catch (\LogicException $caught) {
            $this->assertSame($exception, $caught);
            $this->assertSame([], self::$options);
        }
    }

    public function testKernelBootFailureIsReportedByTheRequestInDebugMode()
    {
        $kernel = $this->createMock(TestKernelInterface::class);
        $kernel->method('isDebug')->willReturn(true);
        $kernel->expects($this->exactly(2))->method('boot')->willThrowException(new \LogicException('Boot failed'));
        $kernel->expects($this->once())->method('handle')->willReturn(new Response('', 500));

        $this->assertSame(0, (new PamWorkerRunner($kernel, 1))->run());
        $this->assertSame(1, self::$completedRequests);
    }

    public function testRunDoesNotCollectCyclesBeforeTheRootBufferIsHalfFull()
    {
        $application = $this->createStub(TestAppInterface::class);
        $application->method('handle')->willReturn(new Response());
        FrankenPhpWorkerRunnerTest::$gcStatus = ['roots' => 5000, 'threshold' => 10001];

        $this->assertSame(0, (new PamWorkerRunner($application, 500))->run());
        $this->assertSame(0, FrankenPhpWorkerRunnerTest::$gcCollections);
    }

    public function testRunCollectsCyclesWhenTheRootBufferIsHalfFull()
    {
        $application = $this->createStub(TestAppInterface::class);
        $application->method('handle')->willReturn(new Response());
        FrankenPhpWorkerRunnerTest::$gcStatus = ['roots' => 5001, 'threshold' => 10001];

        $this->assertSame(0, (new PamWorkerRunner($application, 500))->run());
        $this->assertSame(1, FrankenPhpWorkerRunnerTest::$gcCollections);
    }

    public function testKernelTerminatesBeforeTheRequestEnds()
    {
        $response = $this->createMock(Response::class);
        $flushed = false;
        $response->expects($this->once())->method('send')->willReturnCallback(static function (bool $flush = true) use (&$flushed, $response) {
            $flushed = $flush;

            return $response;
        });
        $handledRequest = null;
        $application = $this->createMock(TestAppInterface::class);
        $application->expects($this->once())->method('handle')->willReturnCallback(static function (Request $request) use (&$handledRequest, $response) {
            $handledRequest = $request;

            return $response;
        });
        $termination = null;
        $application->expects($this->once())->method('terminate')->willReturnCallback(static function (Request $request, Response $terminatedResponse) use (&$termination, &$flushed) {
            $termination = [self::$handlingRequest, $flushed, $request, $terminatedResponse];
        });

        $this->assertSame(0, (new PamWorkerRunner($application, 1))->run());
        $this->assertSame([true, true, $handledRequest, $response], $termination);
        $this->assertFalse(self::$handlingRequest);
    }

    public function testEachRequestReportsItsOwnMemoryPeak()
    {
        $peaks = [];
        $application = $this->createMock(TestAppInterface::class);
        $application->expects($this->exactly(2))->method('handle')->willReturnCallback(static function () use (&$peaks): Response {
            if (!$peaks) {
                $allocation = str_repeat('x', 10 * 1024 * 1024);
                unset($allocation);
            }
            $peaks[] = memory_get_peak_usage();

            return new Response();
        });
        self::$requests = 2;

        (new PamWorkerRunner($application, 2))->run();

        $this->assertLessThan($peaks[0] - 5 * 1024 * 1024, $peaks[1]);
    }

    #[DataProvider('provideTerminationFailures')]
    public function testTerminationFailureIsReportedAndTheWorkerKeepsServing(\Throwable $failure)
    {
        $application = $this->createMock(TestAppInterface::class);
        $application->expects($this->exactly(2))->method('handle')->willReturn(new Response());
        $terminated = 0;
        $application->expects($this->exactly(2))->method('terminate')->willReturnCallback(static function () use (&$terminated, $failure) {
            if (1 === ++$terminated) {
                throw $failure;
            }
        });
        self::$requests = 2;
        self::$reportedExceptions = [];

        $this->assertSame(0, (new PamWorkerRunner($application, 500))->run());
        $this->assertSame([$failure], self::$reportedExceptions);
        $this->assertSame(1, self::$completedRequests);
    }

    public static function provideTerminationFailures(): iterable
    {
        yield 'exception' => [new \LogicException('Termination failed')];
        yield 'error' => [new \Error('Termination failed')];
    }

    public function testKernelTerminatesWhenSendingTheResponseFails()
    {
        $exception = new \LogicException('Sending failed');
        $response = $this->createMock(Response::class);
        $response->expects($this->once())->method('send')->willThrowException($exception);
        $application = $this->createMock(TestAppInterface::class);
        $application->expects($this->once())->method('handle')->willReturn($response);
        $termination = null;
        $application->expects($this->once())->method('terminate')->willReturnCallback(static function (Request $request, Response $terminatedResponse) use (&$termination) {
            $termination = [self::$handlingRequest, $terminatedResponse];
        });
        self::$reportedExceptions = [];

        $this->assertSame(0, (new PamWorkerRunner($application, 1))->run());
        $this->assertSame([$exception], self::$reportedExceptions);
        $this->assertSame(0, self::$completedRequests);
        $this->assertSame([true, $response], $termination);
        $this->assertFalse(self::$handlingRequest);
    }

    public function testRunHandlesTheNextRequestWhenSendingTheResponseFails()
    {
        $exception = new \LogicException('Sending failed');
        $failedResponse = $this->createMock(Response::class);
        $failedResponse->expects($this->once())->method('send')->willThrowException($exception);
        $application = $this->createMock(TestAppInterface::class);
        $application->expects($this->exactly(2))->method('handle')->willReturn($failedResponse, new Response());
        $application->expects($this->exactly(2))->method('terminate');
        self::$requests = 2;
        self::$reportedExceptions = [];

        $this->assertSame(0, (new PamWorkerRunner($application, 500))->run());
        $this->assertSame([$exception], self::$reportedExceptions);
        $this->assertSame(1, self::$completedRequests);
    }

    public function testKernelDoesNotTerminateWhenHandlingTheRequestFails()
    {
        $exception = new \LogicException('Handling failed');
        $handled = 0;
        $application = $this->createMock(TestAppInterface::class);
        $application->expects($this->exactly(2))->method('handle')->willReturnCallback(static function () use (&$handled, $exception): Response {
            if (1 === ++$handled) {
                throw $exception;
            }

            return new Response();
        });
        $application->expects($this->once())->method('terminate');
        self::$requests = 2;
        self::$reportedExceptions = [];

        $this->assertSame(0, (new PamWorkerRunner($application, 500))->run());
        $this->assertSame([$exception], self::$reportedExceptions);
        $this->assertSame(1, self::$completedRequests);
    }

    public function testRunWithoutATerminableKernel()
    {
        $application = $this->createMock(HttpKernelInterface::class);
        $application->expects($this->exactly(2))->method('handle')->willReturn(new Response());
        self::$requests = 2;

        $this->assertSame(0, (new PamWorkerRunner($application, 500))->run());
        $this->assertSame(2, self::$completedRequests);
    }

    public function testResponseIsReleasedBeforeTheNextRequest()
    {
        $previousResponse = null;
        $application = $this->createMock(HttpKernelInterface::class);
        $application->expects($this->exactly(2))->method('handle')->willReturnCallback(function () use (&$previousResponse) {
            $this->assertNull($previousResponse?->get());
            $response = new Response();
            $previousResponse = \WeakReference::create($response);

            return $response;
        });
        self::$requests = 2;

        $this->assertSame(0, (new PamWorkerRunner($application, 500))->run());
    }
}
