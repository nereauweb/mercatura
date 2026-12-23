<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Contracts\MessageForwarder;
use App\Support\Connectors\ConnectorCommand;
use App\Support\Connectors\ImportOutcome;

/** Base of the core import commands; connector packages extend App\Support\Connectors\ConnectorCommand directly. */
abstract class ImportCommand extends ConnectorCommand
{
    /** Closes a whole run: a warning, reported once, when a supplier download failed in any of its stages. */
    protected function logRunEnd(string $message): void
    {
        $outcome = ImportOutcome::of($this->import_id);
        $this->db_log('end', $outcome->message($message), $outcome->type());
        if (($report = $outcome->report(app(MessageForwarder::class))) !== null) {
            $this->db_log('report', $report, 'info');
        }
    }
}
