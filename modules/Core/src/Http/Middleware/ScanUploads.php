<?php

declare(strict_types=1);

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Modules\Core\Security\Uploads\VirusScanner;
use Symfony\Component\HttpFoundation\Response;

/**
 * SEC1: every file anyone uploads — brokerages, agents, HQ, website visitors, the API — is checked for viruses before
 * any page or job sees it. An infected file is refused with plain words and logged (never stored); when the scanner
 * is down, CORE_VIRUS_SCAN_UNAVAILABLE decides whether uploads wait ("block") or go through and are flagged ("allow").
 */
final class ScanUploads
{
    public function __construct(private readonly VirusScanner $scanner) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->scanner->enabled() || $request->allFiles() === []) {
            return $next($request);
        }
        foreach ($this->files($request->allFiles()) as $field => $file) {
            if (! $file->isValid()) {
                continue; // Laravel's own validation explains a failed upload
            }
            $scan = $this->scanner->scan($file->getRealPath() ?: $file->getPathname());
            if ($scan['result'] === VirusScanner::INFECTED) {
                @unlink($file->getRealPath() ?: $file->getPathname());
                logger()->warning('upload.virus_blocked', ['signature' => $scan['signature'], 'path' => $request->path(), 'user' => $request->user()?->getAuthIdentifier()]);

                throw ValidationException::withMessages([$field => __('This file has a virus or other harmful content, so it wasn’t uploaded. Please check the file and try again.')]);
            }
            if ($scan['result'] === VirusScanner::UNAVAILABLE) {
                logger()->error('upload.virus_scan_unavailable', ['path' => $request->path()]);
                if (config('core.virus_scan.when_unavailable', 'block') !== 'allow') {
                    throw ValidationException::withMessages([$field => __('We couldn’t check this file for viruses just now, so it wasn’t uploaded. Please try again in a few minutes.')]);
                }
            }
        }

        return $next($request);
    }

    /**
     * Every uploaded file with its field name in dot notation (files[0], photos.2).
     *
     * @param  array<array-key, mixed>  $files
     * @return iterable<string, UploadedFile>
     */
    private function files(array $files, string $prefix = ''): iterable
    {
        foreach ($files as $key => $value) {
            $name = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if ($value instanceof UploadedFile) {
                yield $name => $value;
            } elseif (is_array($value)) {
                yield from $this->files($value, $name);
            }
        }
    }
}
