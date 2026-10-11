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
 * posts these by itself) and throttled by IP. Only the directive and two
 * URLs are logged, each without query string or fragment, so a report never
 * carries a token or an address out of a URL into the log. Everything else
 * in the payload is dropped, and a body that is not a report is answered like
 * one: a reporter gets no oracle.
 */
final class CspReportController extends Controller
{
    public const int MAX_BYTES = 16 * 1024;

    public function __invoke(Request $request): Response
    {
        $length = (int) $request->headers->get('Content-Length', '0');

        if ($length > self::MAX_BYTES) {
            return response('', 413);
        }

        $content = $request->getContent();

        if (strlen($content) > self::MAX_BYTES) {
            return response('', 413);
        }

        $decoded = json_decode($content, true);

        foreach ($this->reports($decoded) as $report) {
            Log::warning('csp.violation', [
                'directive' => $this->text($report['effective-directive'] ?? $report['effectiveDirective'] ?? $report['violated-directive'] ?? null),
                'blocked_uri' => $this->url($report['blocked-uri'] ?? $report['blockedURL'] ?? null),
                'document_uri' => $this->url($report['document-uri'] ?? $report['documentURL'] ?? null),
            ]);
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

        foreach (array_slice($decoded, 0, 20) as $entry) {
            if (is_array($entry) && ($entry['type'] ?? null) === 'csp-violation' && is_array($entry['body'] ?? null)) {
                $reports[] = $entry['body'];
            }
        }

        return $reports;
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) ? mb_substr(preg_replace('/[^\x20-\x7E]/', '', $value) ?? '', 0, 64) : null;
    }

    private function url(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $clean = preg_replace('/[?#].*$/s', '', $value) ?? '';

        return mb_substr(preg_replace('/[^\x20-\x7E]/', '', $clean) ?? '', 0, 200);
    }
}
