<?php

declare(strict_types=1);

namespace App\Support\Connectors;

use App\Contracts\MessageForwarder;
use App\Enums\ReportKind;
use App\Models\ImportLog;
use App\Support\CaughtExceptionLogger;
use App\Support\Reports\ForwardedReport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * How an import run ended. A supplier download that fails does not stop the
 * run: the command goes on with the file of the previous one. Such a run is
 * not a success: it closes as a warning naming the files and the date of the
 * data used in their place, and the wrapper (app:import, the panel jobs) sends
 * one report through the installation's message forwarder.
 *
 * The failures are import_logs rows (event `download_failed`), not state in
 * memory: the stage commands are separate Artisan calls.
 */
final class ImportOutcome
{
    public const EVENT_DOWNLOAD_FAILED = 'download_failed';

    /** One row per supplier whose customizations were imported from files downloaded in the same run. */
    public const EVENT_CUSTOMIZATIONS_IMPORTED = 'customizations_imported';

    /** import_logs.ref_type of a failed download: the connector it belongs to follows. */
    public const REF_DATAFEED = 'datafeed:';

    /** @param  Collection<int, ImportLog>  $failures */
    private function __construct(private readonly int|string|null $importId, private readonly Collection $failures) {}

    /** Outcome of the whole run, or of one command of it when its log context is given. */
    public static function of(int|string|null $importId, ?string $context = null): self
    {
        return new self($importId, ImportLog::query()
            ->where('import_id', (string) $importId)
            ->where('event', self::EVENT_DOWNLOAD_FAILED)
            ->when($context !== null, fn ($q) => $q->where('context', $context))
            ->orderBy('id')->get());
    }

    /** Whether a download of this supplier failed in the run. */
    public static function connectorDegraded(int|string|null $importId, string $connector): bool
    {
        return ImportLog::query()->where('import_id', (string) $importId)->where('event', self::EVENT_DOWNLOAD_FAILED)
            ->where('ref_type', mb_substr(self::REF_DATAFEED.$connector, 0, 32))->exists();
    }

    /** When the supplier's customizations were last imported from fresh files; null when never recorded. */
    public static function lastCustomizationsImport(string $connector): ?Carbon
    {
        $at = ImportLog::query()->where('event', self::EVENT_CUSTOMIZATIONS_IMPORTED)->where('ref_type', 'connector')->where('ref', mb_substr($connector, 0, 32))->max('created_at');

        return $at !== null ? Carbon::parse((string) $at) : null;
    }

    public function degraded(): bool
    {
        return $this->failures->isNotEmpty();
    }

    /** import_logs.type of the closing row. */
    public function type(): string
    {
        return $this->degraded() ? 'warn' : 'success';
    }

    /** The closing message, with the missing files when there are any. */
    public function message(string $message): string
    {
        return $this->degraded()
            ? $message.' - '.__('admin.imports.outcome.degraded', ['count' => $this->failures->count(), 'files' => implode(', ', $this->files())])
            : $message;
    }

    /**
     * Tells the helpdesk about the missing files, once per run. Never breaks the
     * import; returns what to log, or null when there is nothing to report.
     */
    public function report(MessageForwarder $forwarder): ?string
    {
        if (! $this->degraded()) {
            return null;
        }
        if (! $forwarder->isAvailable()) {
            return __('admin.imports.outcome.not_reported');
        }
        try {
            // File names and dates only: a supplier's URL may carry the account's code.
            $reference = $forwarder->forward(new ForwardedReport(
                kind: ReportKind::Bug,
                title: __('admin.imports.outcome.report_title', ['count' => $this->failures->count(), 'date' => now()->format('d/m/Y')]),
                description: __('admin.imports.outcome.report_body', ['files' => implode("\n", array_map(static fn (string $f): string => '- '.$f, $this->files()))]),
                pageUrl: null,
                reporter: ['name' => (string) config('brand.name'), 'email' => (string) config('emails.technical')],
                context: ['reference' => 'import#'.$this->importId, 'reporter_role' => 'system'],
                technical: __('admin.message.forward.tech.reference', ['reference' => 'import#'.$this->importId]),
                attachments: [],
            ));
        } catch (Throwable $e) {
            CaughtExceptionLogger::error('ImportOutcome::report failed', $e, ['import_id' => $this->importId]);

            return __('admin.imports.outcome.report_failed');
        }

        return __('admin.imports.outcome.reported', ['target' => $forwarder->label(), 'reference' => $reference]);
    }

    /** @return list<string> "file (HTTP 401, dati del 22/12/2026 03:01)" */
    private function files(): array
    {
        return array_values($this->failures->map(fn (ImportLog $log): string => self::describe((string) $log->ref, $log->source_ref, (string) $log->message))->all());
    }

    private static function describe(string $file, ?string $usedFrom, string $reason): string
    {
        return $usedFrom !== null
            ? __('admin.imports.outcome.file', ['file' => $file, 'reason' => $reason, 'date' => Carbon::parse($usedFrom)->format('d/m/Y H:i')])
            : __('admin.imports.outcome.file_without_data', ['file' => $file, 'reason' => $reason]);
    }
}
