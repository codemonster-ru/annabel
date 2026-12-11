<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support;

use Codemonster\Razor\Exceptions\RazorException;
use Throwable;

/** @internal Correlates selected CMS failure responses with the PHP diagnostics channel. */
final class FailureDiagnostics
{
    /** @param array<string,mixed> $fields Application-selected diagnostic metadata. */
    public static function record(string $event, string $reference, int $status, Throwable $error, array $fields = []): void
    {
        try {
            error_log($event . ' ' . json_encode([
                'ref' => $reference, 'status' => $status, 'class' => get_debug_type($error), 'line' => $error->getLine(),
            ] + $fields, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            // The public error response must not depend on diagnostic delivery.
        }
    }

    /**
     * @param array<string,string> $sources Canonical paths resolved by the active locator and their admitted relative paths.
     * @return array{file:string,line:int,precision:string}|null
     */
    public static function templateLocation(Throwable $error, array $sources): ?array
    {
        if (!$error instanceof RazorException || $sources === [] || strlen($error->getMessage()) > 65536) {
            return null;
        }

        $message = $error->getMessage();
        $cause = $error->getPrevious();
        if ($cause === null) {
            return null;
        }
        $causeMessage = $cause->getMessage();
        $prefix = $causeMessage . ' ';
        if (str_starts_with($message, $prefix)) {
            $message = substr($message, strlen($prefix));
        }
        preg_match_all(
            '~Unable to (?:render|parse generated PHP for) Razor view \[[a-z][a-z0-9_.-]{0,239}\]\. Source (at|near) \[([^\r\n\]]{1,4096}):([1-9][0-9]{0,8})\]\.~',
            $message,
            $matches,
            PREG_SET_ORDER,
        );
        foreach ($matches as [, $precision, $path, $line]) {
            if (isset($sources[$path])) {
                return ['file' => $sources[$path], 'line' => (int) $line, 'precision' => $precision];
            }
        }
        if (str_starts_with($message, 'Unable to compile Razor view [')
            && preg_match('~(?:\[([^\r\n\]]{1,4096}):([1-9][0-9]{0,8})\]| in ([^\r\n]{1,4096}):([1-9][0-9]{0,8}) \(component boundary\))\z~', $causeMessage, $match)
        ) {
            $path = $match[1] !== '' ? $match[1] : $match[3];
            if (isset($sources[$path])) {
                return [
                    'file' => $sources[$path], 'line' => (int) ($match[2] !== '' ? $match[2] : $match[4]),
                    'precision' => $match[1] !== '' ? 'at' : 'near',
                ];
            }
        }

        return null;
    }
}
