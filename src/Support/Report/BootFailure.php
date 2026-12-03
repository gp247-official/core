<?php

namespace GP247\Core\Support\Report;

/**
 * Stops the application when core cannot boot (helpers not loaded, database unreachable).
 * The full message — driver error, file and line — goes to the error report and, on the
 * console, to the operator. A web visitor gets a plain HTTP 503 page that names nothing
 * internal: no path, no host, no driver message. Only a non-production site with APP_DEBUG
 * on shows the message on the page, escaped.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-report-channels-env
 */
final class BootFailure
{
    /** Seconds a client or proxy is asked to wait before trying again. */
    public const RETRY_AFTER_SECONDS = 60;

    /**
     * Report the failure, answer the visitor or operator, and end the process.
     *
     * @param string $message    Full internal message (for the report and the console).
     * @param bool   $console    Whether the process is a console command.
     * @param bool   $showDetail Whether a web page may show the message (debug, not production).
     * @return never
     */
    public static function halt(string $message, bool $console, bool $showDetail): never
    {
        if (function_exists('gp247_report')) {
            gp247_report($message);
        }
        if ($console) {
            echo $message . PHP_EOL;
            exit;
        }
        if (!headers_sent()) {
            http_response_code(503);
            header('Content-Type: text/html; charset=UTF-8');
            header('Retry-After: ' . self::RETRY_AFTER_SECONDS);
            header('Cache-Control: no-store');
        }
        echo self::page($showDetail ? $message : null);
        exit;
    }

    /**
     * The HTML page shown to a web visitor.
     *
     * @param string|null $detail Message to show (escaped); null shows nothing internal.
     * @return string
     */
    public static function page(?string $detail = null): string
    {
        $extra = $detail === null
            ? ''
            : '<pre style="white-space:pre-wrap;text-align:left">' . htmlspecialchars($detail, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>';

        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex">'
            . '<title>Service temporarily unavailable</title></head>'
            . '<body style="font-family:system-ui,sans-serif;max-width:40rem;margin:4rem auto;padding:0 1rem;text-align:center">'
            . '<h1>Service temporarily unavailable</h1>'
            . '<p>The site cannot serve this page right now. Please try again in a minute.</p>'
            . $extra
            . '</body></html>';
    }
}
