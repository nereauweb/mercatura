<?php

declare(strict_types=1);

namespace App\Support\Connectors;

use App\Contracts\ImportConnector;
use App\Contracts\MessageForwarder;

/** What the two wrappers of an import run (app:import and the panel jobs) write when it, or one supplier in it, is done. */
trait ConcludesImportRuns
{
    /** @var array<string, true> connectors with a command that ended with an error code in this run */
    protected array $failedConnectors = [];

    /** Closes a whole run: a warning, reported once, when a supplier download failed in any of its stages. */
    protected function logRunEnd(string $message): void
    {
        $outcome = ImportOutcome::of($this->import_id);
        $this->db_log('end', $outcome->message($message), $outcome->type());
        if (($report = $outcome->report(app(MessageForwarder::class))) !== null) {
            $this->db_log('report', $report, 'info');
        }
    }

    /**
     * The supplier's customizations are up to date: cleanup:customizations counts
     * its days from here. Not so when the run was told not to download, when a
     * download of this supplier failed or when one of its commands did: its rows
     * were then rewritten from old files, and a row missing there proves nothing.
     */
    protected function recordCustomizations(ImportConnector $connector): void
    {
        if (! $this->download_data || isset($this->failedConnectors[$connector->key()]) || ImportOutcome::connectorDegraded($this->import_id, $connector->key())) {
            return;
        }
        $this->db_log(ImportOutcome::EVENT_CUSTOMIZATIONS_IMPORTED, __('admin.imports.outcome.customizations_imported', ['connector' => $connector->label()]), 'success', 'connector', $connector->key());
    }
}
