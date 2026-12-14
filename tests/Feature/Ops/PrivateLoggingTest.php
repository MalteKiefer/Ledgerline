<?php

declare(strict_types=1);

namespace Tests\Feature\Ops;

use App\Services\Ops\ErrorRecorder;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

final class PrivateLoggingTest extends TestCase
{
    private const MARKER = 'CanaryPrivateMetadata4937';

    public function test_stacked_and_emergency_logs_discard_arbitrary_messages_and_context(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ledgerline-log-');
        $this->assertIsString($path);
        config([
            'logging.channels.probe' => ['driver' => 'single', 'path' => $path, 'replace_placeholders' => true],
            'logging.channels.emergency.path' => $path,
        ]);
        try {
            Context::add('private', self::MARKER);
            $logger = Log::stack(['probe']);
            $logger->debug('reset email '.self::MARKER.' {recipient}', ['recipient' => self::MARKER]);
            $error = new RuntimeException('SELECT '.self::MARKER);
            $logger->error('Server exception', ErrorRecorder::diagnostics($error) + [
                'user_id' => 99455823, 'exception' => $error, 'body' => [self::MARKER],
            ]);
            $logger->warning('Backup notification failed', ['channel' => 'mail', 'job' => 99455823, 'error' => RuntimeException::class]);
            Log::channel(self::MARKER)->warning(self::MARKER);
            $output = file_get_contents($path);
            $this->assertIsString($output);
            $this->assertStringContainsString('Logging configuration failed', $output);
            $this->assertStringContainsString('Application event', $output);
            $this->assertStringContainsString('Server exception', $output);
            $this->assertStringContainsString(ErrorRecorder::diagnostics($error)['fingerprint'], $output);
            $this->assertStringContainsString('RuntimeException', $output);
            $this->assertStringContainsString('Backup notification failed', $output);
            $this->assertStringContainsString('mail', $output);
            $this->assertStringNotContainsString(self::MARKER, $output);
            $this->assertStringNotContainsString('99455823', $output);
        } finally {
            unlink($path);
        }
    }

    public function test_anonymous_exceptions_do_not_expose_their_source_path(): void
    {
        $exception = new class(self::MARKER) extends RuntimeException {};
        $diagnostics = ErrorRecorder::diagnostics($exception);
        $this->assertSame('AnonymousException', $diagnostics['type']);
        $this->assertStringNotContainsString(__FILE__, serialize($diagnostics));
        $this->assertStringNotContainsString(self::MARKER, serialize($diagnostics));
    }
}
