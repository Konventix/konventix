<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Receives Content-Security-Policy violation reports from browsers (#399):
 * the legacy `report-uri` body (`application/csp-report`) and the Reporting
 * API's (`application/reports+json`).
 *
 * Unauthenticated, outside the `web` group (no session, no CSRF — a browser
 * posts these by itself) and throttled by IP. Only the disposition, the
 * directive, three URLs (blocked, document, source file) and the script
 * sample are logged. The URLs lose query string and fragment, so a report
 * never carries a token or an address out of a URL into the log. The sample
 * is the start of the blocked inline script, which the browser sends only
 * because the policy asks for `'report-sample'`: at most 40 characters as
 * sent by the browser, capped again here at 64 printable characters, too
 * short to carry a secret worth the name. Everything else in the payload is
 * dropped, and a body that is not a report is answered like one: a reporter
 * gets no oracle.
 *
 * A report whose source file or blocked URI has a browser-extension scheme
 * is noise from the visitor's own browser, not from the application: it is
 * logged at info (which the platform drops) with `origin` = `extension`;
 * everything else stays a warning.
 */
final class CspReportController extends Controller
{
    public const int MAX_BYTES = 16 * 1024;

    public const int MAX_REPORTS = 5;

    public function __invoke(Request $request): Response
    {
        $length = (int) $request->headers->get('Content-Length', '0');

        if ($length > self::MAX_BYTES) {
            return response('', 413);
        }

        // Read at most MAX_BYTES + 1: chunked bodies carry no Content-Length.
        $stream = $request->getContent(true);
        $content = stream_get_contents($stream, self::MAX_BYTES + 1, 0);

        if ($content === false || strlen($content) > self::MAX_BYTES) {
            return response('', 413);
        }

        $decoded = json_decode($content, true);

        foreach ($this->reports($decoded) as $report) {
            $blocked = $report['blocked-uri'] ?? $report['blockedURL'] ?? null;
            $source = $report['source-file'] ?? $report['sourceFile'] ?? null;

            $context = [
                'disposition' => $this->disposition($report['disposition'] ?? null),
                'directive' => $this->text($report['effective-directive'] ?? $report['effectiveDirective'] ?? $report['violated-directive'] ?? null),
                'blocked_uri' => $this->url($blocked),
                'document_uri' => $this->url($report['document-uri'] ?? $report['documentURL'] ?? null),
                'sample' => $this->text($report['script-sample'] ?? $report['sample'] ?? null),
                'source_file' => $this->url($source),
            ];

            if ($this->isExtension($blocked) || $this->isExtension($source)) {
                Log::info('csp.violation', $context + ['origin' => 'extension']);

                continue;
            }

            Log::warning('csp.violation', $context);
        }

        return response()->noContent();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function reports(mixed $decoded): array
    {
        if (! is_array($decoded)) {
            return [];
        }

        if (isset($decoded['csp-report']) && is_array($decoded['csp-report'])) {
            return [$decoded['csp-report']];
        }

        $reports = [];

        foreach (array_slice($decoded, 0, self::MAX_REPORTS) as $entry) {
            if (is_array($entry) && ($entry['type'] ?? null) === 'csp-violation' && is_array($entry['body'] ?? null)) {
                $reports[] = $entry['body'];
            }
        }

        return $reports;
    }

    /**
     * `enforce` for a block by the enforced policy, `report` for a measurement
     * by the Report-Only one (both body formats carry it); anything else null.
     */
    private function disposition(mixed $value): ?string
    {
        return is_string($value) && in_array($value, ['enforce', 'report'], true) ? $value : null;
    }

    /**
     * Which throttle bucket a body belongs to, read the same bounded way the
     * controller reads it: blocks by the enforced policy must not be swallowed
     * by the volume of Report-Only measurements from the same address (a LAN
     * event is one NAT IP).
     */
    public static function bucket(Request $request): string
    {
        $stream = $request->getContent(true);
        $content = stream_get_contents($stream, self::MAX_BYTES + 1, 0);

        return is_string($content) && preg_match('/"disposition"\s*:\s*"report"/', $content) === 1 ? 'report' : 'enforce';
    }

    /**
     * Judged on the raw value, before url() shortens it.
     */
    private function isExtension(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        foreach (['chrome-extension://', 'moz-extension://', 'safari-web-extension://', 'safari-extension://'] as $scheme) {
            if (str_starts_with(strtolower($value), $scheme)) {
                return true;
            }
        }

        return false;
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) ? mb_substr($this->printable($value), 0, 64) : null;
    }

    /**
     * Scheme + host + a sanitised path: the first segment stays, every further
     * long segment (tokens, ULIDs, signatures) becomes `:id`. Never userinfo,
     * query or fragment.
     */
    private function url(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $clean = $this->printable($value);
        $parts = parse_url($clean);

        if ($parts === false || ! isset($parts['scheme'])) {
            return mb_substr(preg_replace('/[?#\/].*$/s', '', $clean) ?? '', 0, 64);
        }

        if (! isset($parts['host'])) {
            return mb_substr($parts['scheme'], 0, 16);
        }

        $out = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        $segments = array_values(array_filter(explode('/', $parts['path'] ?? ''), static fn (string $s): bool => $s !== ''));

        foreach ($segments as $i => $segment) {
            $out .= '/'.($i > 0 && strlen($segment) > 16 ? ':id' : $segment);
        }

        return mb_substr($segments === [] && isset($parts['path']) ? $out.'/' : $out, 0, 200);
    }

    private function printable(string $value): string
    {
        return preg_replace('/[^\x20-\x7E]/', '', $value) ?? '';
    }
}
