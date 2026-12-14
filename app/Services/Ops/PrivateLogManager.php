<?php

declare(strict_types=1);

namespace App\Services\Ops;

use Illuminate\Log\LogManager;
use Monolog\Handler\HandlerInterface;
use Monolog\Handler\ProcessableHandlerInterface;
use Monolog\LogRecord;
use Throwable;

/**
 * Filter records after interpolation and context enrichment, immediately before
 * formatting. This also covers Laravel Cloud socket channels, stacks and the
 * emergency file handler used when the configured channel cannot be created.
 */
final class PrivateLogManager extends LogManager
{
    /** @param array<string, mixed> $config */
    protected function prepareHandler(HandlerInterface $handler, array $config = []): HandlerInterface
    {
        if ($handler instanceof ProcessableHandlerInterface) {
            $handler->pushProcessor(self::minimize(...));
        }

        return parent::prepareHandler($handler, $config);
    }

    private static function minimize(LogRecord $record): LogRecord
    {
        // Vendor diagnostics and the log mail transport can contain complete
        // messages, credentials, query bindings and URLs in arbitrary formats.
        $message = match ($record->message) {
            'Server exception', 'Backup notification failed', 'Channel notification failed' => $record->message,
            'Unable to create configured logger. Using emergency logger.' => 'Logging configuration failed',
            default => 'Application event',
        };

        $context = [];
        $type = $record->context['type'] ?? $record->context['error'] ?? null;
        if ($message !== 'Application event' && is_string($type) && ! str_contains($type, "\0")
            && class_exists($type, false) && is_a($type, Throwable::class, true)) {
            $context['type'] = $type;
        }
        $fingerprint = $record->context['fingerprint'] ?? null;
        if ($message === 'Server exception' && is_string($fingerprint) && preg_match('/\A[a-f0-9]{40}\z/', $fingerprint)) {
            $context['fingerprint'] = $fingerprint;
        }
        $channel = $record->context['channel'] ?? null;
        if (in_array($message, ['Backup notification failed', 'Channel notification failed'], true)
            && in_array($channel, ['ntfy', 'mail', 'desktop', 'webhook'], true)) {
            $context['channel'] = $channel;
        }

        return $record->with(message: $message, context: $context, extra: [], channel: 'ledgerline');
    }
}
