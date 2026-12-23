<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\Privacy\ExportCustomerData;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** "Esporta dati" of the customer record: the ZIP is built for this download and deleted after it. */
final class CustomerDataExportController extends Controller
{
    public function __invoke(Customer $customer, ExportCustomerData $export): BinaryFileResponse
    {
        Gate::authorize('exportData', $customer);
        Log::info('Customer data exported', ['customer_id' => $customer->id, 'admin_id' => auth()->id()]);

        return response()->download($export->handle($customer), 'dati-cliente-'.$customer->id.'-'.now()->format('Ymd').'.zip', [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'private, no-store',
        ])->deleteFileAfterSend();
    }
}
