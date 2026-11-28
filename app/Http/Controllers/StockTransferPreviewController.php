<?php

namespace App\Http\Controllers;

use App\Models\StockTransfer;
use App\Support\Settings;
use Illuminate\Contracts\View\View;

class StockTransferPreviewController extends Controller
{
    /**
     * Render the saved stock transfer as a printable document.
     */
    public function __invoke(StockTransfer $stockTransfer): View
    {
        $stockTransfer->load(['product', 'sourceWarehouse', 'destinationWarehouse', 'creator']);

        $settings = Settings::all();

        return view('stock-transfers.preview', [
            'transfer' => $stockTransfer,
            'store' => [
                'name' => filled($settings['company_name'] ?? null) ? (string) $settings['company_name'] : (string) config('app.name'),
                'address' => (string) ($settings['company_address'] ?? ''),
                'phone' => (string) ($settings['company_phone'] ?? ''),
            ],
            'invoiceFooter' => filled($settings['invoice_footer'] ?? null) ? (string) $settings['invoice_footer'] : (string) __('stock_transfers.footer'),
        ]);
    }
}
