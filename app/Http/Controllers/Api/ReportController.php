<?php

namespace App\Http\Controllers\Api;

use App\Exports\ReportExport;
use App\Http\Controllers\Controller;
use App\Models\Cooperative;
use App\Models\Expense;
use App\Models\Farmer;
use App\Models\Fisherfolk;
use App\Models\FisheryRecord;
use App\Models\Harvest;
use App\Models\Inventory;
use App\Models\NurseryRecord;
use App\Models\Planting;
use App\Models\Report;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class ReportController extends Controller
{
    private ?Report $currentReport = null;
    private array $currentReportFilters = [];

    public function index()
    {
        $reports = Report::latest('generated_at')->get();

        return response()->json([
            'reports' => $reports,
            'message' => 'Reports fetched successfully.',
        ]);
    }

    public function dateRange(Request $request)
    {
        $validated = $request->validate([
            'type' => ['required', Rule::in(['Production', 'Fishery', 'Livestock & Poultry', 'Financial', 'Census', 'Inventory'])],
            'module' => 'required|string|max:255',
        ]);

        [$from, $to] = $this->resolveModuleDateRange($validated['type'], $validated['module']);

        return response()->json([
            'period_from' => $from,
            'period_to' => $to,
            'has_data' => (bool) ($from && $to),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'type' => ['required', Rule::in(['Production', 'Fishery', 'Livestock & Poultry', 'Financial', 'Census', 'Inventory'])],
            'module' => 'required|string|max:255',
            'period_from' => 'required|date',
            'period_to' => 'required|date|after_or_equal:period_from',
            'format' => ['required', Rule::in(['PDF', 'XLSX'])],
            'status' => ['required', Rule::in(['Published', 'Pending Review', 'Draft'])],
            'notes' => 'nullable|string|max:2000',
            'filters' => 'nullable|array',
            'selected_fields' => 'nullable|array|min:1',
            'selected_fields.*' => 'string|max:255',
        ]);

        [$availableFrom, $availableTo] = $this->resolveModuleDateRange($validated['type'], $validated['module']);
        if (!$availableFrom || !$availableTo) {
            return response()->json([
                'errors' => [
                    'module' => 'No dated records available yet for the selected data module.',
                ],
            ], 422);
        }

        if ($validated['period_from'] < $availableFrom || $validated['period_from'] > $availableTo) {
            return response()->json([
                'errors' => [
                    'period_from' => "Start date must be within available module dates ({$availableFrom} to {$availableTo}).",
                ],
            ], 422);
        }

        if ($validated['period_to'] < $availableFrom || $validated['period_to'] > $availableTo) {
            return response()->json([
                'errors' => [
                    'period_to' => "End date must be within available module dates ({$availableFrom} to {$availableTo}).",
                ],
            ], 422);
        }

        $validated['generated_by'] = Auth::user()->name ?? 'System';
        $validated['generated_at'] = now();
        $report = Report::create($validated);

        // The PDF/XLSX is not built here: download() regenerates it on every request anyway,
        // and building a large PDF inside this request exceeded PHP's time/memory limits in
        // production (fatal error -> 500 with no CORS headers).

        return response()->json([
            'data' => $report->fresh(),
            'message' => 'Report generated successfully.',
        ], 201);
    }

    public function preview(Report $report)
    {
        $data = $this->fetchReportData($report);

        return response()->json([
            'headers'    => $data['headers']    ?? [],
            'rows'       => $data['rows']       ?? [],
            'total'      => $data['total']      ?? null,
            'summary'    => $data['summary']    ?? null,
            'stats'      => $data['stats']      ?? null,
            'site_label' => $data['site_label'] ?? null,
        ]);
    }

    public function download(Request $request, Report $report)
    {
        $footerLabel = $this->reportFooterLabel($request->query('action'));

        try {
            $filePath = $this->generateFile($report, $footerLabel);
            $report->update(['file_path' => $filePath]);
            $report->refresh();
        } catch (\Throwable $e) {
            \Log::error("Report regeneration failed for ID {$report->id}: " . $e->getMessage());
        }

        if (!$report->file_path || !Storage::exists($report->file_path)) {
            return response()->json([
                'message' => 'No file available for this report yet.',
            ], 404);
        }

        $mime = $report->format === 'PDF'
            ? 'application/pdf'
            : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

        $ext = strtolower($report->format);
        $filename = "{$report->title}.{$ext}";

        return Storage::download($report->file_path, $filename, [
            'Content-Type' => $mime,
        ]);
    }

    public function destroy(Report $report)
    {
        if ($report->file_path && Storage::exists($report->file_path)) {
            Storage::delete($report->file_path);
        }

        $report->delete();

        return response()->json([
            'message' => 'Report deleted successfully.',
        ]);
    }

    private function generateFile(Report $report, string $footerLabel = 'Generated'): string
    {
        // Large reports (e.g. full Farmer Registry as PDF) need more than PHP's defaults.
        @set_time_limit(300);
        @ini_set('memory_limit', '1024M');

        $data = $this->fetchReportData($report);
        $safeName = preg_replace('/[^A-Za-z0-9_\-]/', '_', $report->type);
        $filename = "{$report->id}_{$safeName}";

        Storage::makeDirectory('reports');

        if ($report->format === 'PDF') {
            $pdf = Pdf::loadView('reports.template', compact('report', 'data', 'footerLabel'))
                ->setPaper('a4', 'landscape');
            $path = "reports/{$filename}.pdf";
            Storage::put($path, $pdf->output());
        } else {
            $path = "reports/{$filename}.xlsx";
            Excel::store(new ReportExport($report, $data), $path);
        }

        return $path;
    }

    private function reportFooterLabel(?string $action): string
    {
        return match (strtolower((string) $action)) {
            'printed', 'print' => 'Printed',
            'download', 'downloaded' => 'Download',
            default => 'Generated',
        };
    }

    private function fetchReportData(Report $report): array
    {
        $this->currentReport = $report;
        $this->currentReportFilters = $this->normalizeFilters($report->filters);

        return match ($report->type) {
            default => $this->fetchByModule($report),
            'Production' => $this->fetchProduction($report->period_from, $report->period_to),
            'Fishery' => $this->fetchFishery($report->period_from, $report->period_to),
            'Livestock & Poultry' => $this->fetchLivestock(),
            'Financial' => $this->fetchFinancial($report->period_from, $report->period_to),
            'Census' => $this->fetchCensus(),
            'Inventory' => $this->fetchInventory(),
        };
    }

    private function textValue(mixed $value, string $fallback = 'Not Available'): string
    {
        $normalized = is_string($value) ? trim($value) : $value;

        if ($normalized === null || $normalized === '') {
            return $fallback;
        }

        return (string) $normalized;
    }

    private function numberValue(mixed $value, int $decimals = 2): string
    {
        return number_format((float) ($value ?? 0), $decimals);
    }

    private function measurementValue(mixed $value, ?string $defaultUnit = null, string $fallback = 'Not Available', int $decimals = 2): string
    {
        $normalized = is_string($value) ? trim($value) : $value;

        if ($normalized === null || $normalized === '') {
            return $fallback;
        }

        if (is_string($normalized) && preg_match('/[A-Za-z]/', $normalized)) {
            return $normalized;
        }

        $formatted = number_format((float) $normalized, $decimals);

        return $defaultUnit ? "{$formatted} {$defaultUnit}" : $formatted;
    }

    private function quantityUnitValue(mixed $value): string
    {
        $normalized = is_string($value) ? trim($value) : (string) ($value ?? '');

        if ($normalized === '') {
            return 'Unspecified';
        }

        if (preg_match('/^[\d,]+(?:\.\d+)?\s+(.+)$/', $normalized, $matches)) {
            return $this->textValue($matches[1], 'Unspecified');
        }

        return 'Unspecified';
    }

    private function dateValue(mixed $value, string $fallback = 'Not Available'): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return $this->textValue($value, $fallback);
    }

    private function fetchProduction($from, $to): array
    {
        if ($this->currentReport?->module === 'City Plant Nursery Production Records') {
            return $this->fetchNurseryProduction($from, $to);
        }

        if ($this->currentReport?->module === 'Planting Records') {
            return $this->fetchPlanting($from, $to);
        }

        $filters = $this->currentReportFilters;
        $harvests = Harvest::with(['farmer', 'barangay', 'crop'])
            ->whereBetween('dateHarvested', [$from, $to])
            ->when(isset($filters['barangay_id']), fn ($query) => $query->where('barangay_id', $filters['barangay_id']))
            ->when(isset($filters['barangay']), fn ($query) => $query->whereHas('barangay', fn ($relation) => $relation->where('name', $filters['barangay'])))
            ->when(isset($filters['crop_id']), fn ($query) => $query->where('crop_id', $filters['crop_id']))
            ->when(isset($filters['crop']), fn ($query) => $query->whereHas('crop', fn ($relation) => $relation->where('category', $filters['crop'])))
            ->when(isset($filters['crop_variety']), fn ($query) => $query->where('crop_variety', 'like', '%'.$filters['crop_variety'].'%'))
            ->when(isset($filters['farmer_id']), fn ($query) => $query->where('farmer_id', $filters['farmer_id']))
            ->when(isset($filters['quality']), fn ($query) => $query->where('quality', $filters['quality']))
            ->orderBy('dateHarvested')
            ->get();

        $availableFields = [
            'farmer' => 'Farmer',
            'crop' => 'Crop Planted',
            'crop_variety' => 'Type / Variety',
            'area_harvested' => 'Area Harvested (ha)',
            'average_yield' => 'Average Yield (MT/ha)',
            'production' => 'Production (MT)',
            'barangay' => 'Farm Location',
            'date_harvested' => 'Date Harvested',
            'quantity' => 'Quantity / Yield',
            'quantity_unit' => 'Unit',
            'quality' => 'Quality',
            'value' => 'Value (PHP)',
        ];

        return $this->buildRows(
            $availableFields,
            $harvests,
            fn ($h, $field) => match ($field) {
                'farmer' => $this->textValue(trim(($h->farmer->first_name ?? '') . ' ' . ($h->farmer->last_name ?? '')), 'Not specified'),
                'crop' => $this->textValue($h->crop->name ?? $h->crop->category ?? null, 'Unknown Crop'),
                'crop_variety' => $this->textValue($h->crop_variety, 'Unspecified'),
                'area_harvested' => $this->measurementValue($h->area_harvested, 'ha', 'N/A'),
                'average_yield' => $this->measurementValue($h->average_yield, 'MT/ha', 'N/A'),
                'production' => $this->measurementValue($h->production, 'MT', 'N/A'),
                'barangay' => $this->textValue($h->barangay->name ?? null, 'Unknown Barangay'),
                'date_harvested' => $this->dateValue($h->dateHarvested, 'Unknown Date'),
                'quantity' => $this->measurementValue($h->quantity),
                'quantity_unit' => $this->quantityUnitValue($h->quantity),
                'quality' => $this->textValue($h->quality, 'Unspecified'),
                'value' => $this->numberValue($h->value),
                default => '',
            }
        );
    }

    private function fetchNurseryProduction($from, $to): array
    {
        $filters = $this->currentReportFilters;
        $records = NurseryRecord::query()
            ->whereBetween('record_date', [$from, $to])
            ->when(isset($filters['activity']), fn ($query) => $query->where('activity', $filters['activity']))
            ->when(isset($filters['crop_item']), fn ($query) => $query->where('crop_item', $filters['crop_item']))
            ->orderBy('record_date')
            ->get();

        $rows = [];

        $collectionSummary = $records
            ->filter(fn ($record) => ($record->metadata['section'] ?? null) === 'Collection of Scion/Seeds/Seedlings')
            ->groupBy(fn ($record) => ($record->metadata['month'] ?? $record->record_date?->format('Y-m')) . '|' . ($record->metadata['category'] ?? $record->activity));

        foreach ($collectionSummary as $key => $items) {
            [$month, $category] = explode('|', $key);
            $rows[] = [
                'Summary of Collection',
                $this->formatReportMonth($month),
                $category,
                'Total Collected',
                $this->numberValue($items->sum('quantity'), 0) . ' ' . ($items->first()->unit ?? ''),
            ];
        }

        $germinationRecords = $records
            ->filter(fn ($record) => ($record->metadata['section'] ?? null) === 'Germination of Seeds');

        $totalSeedsPlanted = $germinationRecords->sum(fn ($record) => (float) ($record->metadata['total_seeds_planted'] ?? 0));
        $totalGerminated = $germinationRecords->sum(fn ($record) => (float) ($record->metadata['total_germinated'] ?? $record->quantity));
        $germinationRate = $totalSeedsPlanted > 0 ? ($totalGerminated / $totalSeedsPlanted) * 100 : 0;

        if ($germinationRecords->isNotEmpty()) {
            $rows[] = ['Germination Summary & Status', 'All', 'Total seeds sown/planted', 'All species combined', $this->numberValue($totalSeedsPlanted, 0) . ' seeds'];
            $rows[] = ['Germination Summary & Status', 'All', 'Total seeds germinated', 'Up to reporting date', $this->numberValue($totalGerminated, 0) . ' seeds'];
            $rows[] = ['Germination Summary & Status', 'All', 'Average germination rate', '(Total germinated / Total sown) x 100', $this->numberValue($germinationRate, 1) . '%'];
            $rows[] = ['Germination Summary & Status', 'All', 'Failed / non-germinated', 'Computed balance', $this->numberValue(max(0, $totalSeedsPlanted - $totalGerminated), 0) . ' seeds'];
        }

        $baggingRecords = $records
            ->filter(fn ($record) => ($record->metadata['section'] ?? null) === 'Soil / Potting Media Bagging');

        $totalBagsPrepared = $baggingRecords
            ->filter(fn ($record) => ($record->metadata['entry_type'] ?? null) === 'Bagging Production Record')
            ->sum(fn ($record) => (float) ($record->metadata['quantity_bagged'] ?? $record->quantity));

        if ($baggingRecords->isNotEmpty()) {
            $rows[] = ['Inventory & Usage Summary', 'All', 'Total bags prepared', 'Small + Medium + Large + XL', $this->numberValue($totalBagsPrepared, 0) . ' pcs'];
            foreach ($baggingRecords->filter(fn ($record) => ($record->metadata['entry_type'] ?? null) === 'Mixture Composition') as $record) {
                $rows[] = [
                    'Inventory & Usage Summary',
                    $this->formatReportMonth($record->metadata['month'] ?? null),
                    $record->metadata['component'] ?? $record->crop_item,
                    trim(($record->metadata['specification'] ?? '') . ' ' . ($record->metadata['proportion'] ?? '')),
                    $record->metadata['cost_per_unit'] ? ('PHP ' . $this->numberValue($record->metadata['cost_per_unit'])) : 'Not specified',
                ];
            }
        }

        $inventoryItems = Inventory::with('transactions')
            ->where(function ($query) {
                $query->where('category', 'City Plant Nursery Production')
                    ->orWhere('commodity', 'City Plant Nursery Production')
                    ->orWhere('remarks', 'like', '%City Plant Nursery Production%');
            })
            ->get();

        foreach ($inventoryItems as $item) {
            $distributed = $item->transactions
                ->where('type', 'OUT')
                ->filter(fn ($transaction) => $transaction->transaction_date >= $from && $transaction->transaction_date <= $to)
                ->sum('quantity');

            $rows[] = [
                'Production Output',
                (string) ($item->year ?? 'N/A'),
                $item->name,
                'Distributed / Issued: ' . $this->numberValue($distributed, 0) . ' ' . $item->unit,
                'Stock on Hand: ' . $this->numberValue($item->stock, 0) . ' ' . $item->unit,
            ];
        }

        return [
            'headers' => ['Report Section', 'Month / Period', 'Category / Item', 'Details', 'Figures'],
            'rows' => $rows,
        ];
    }

    private function formatReportMonth(?string $month): string
    {
        if (!$month) {
            return 'N/A';
        }

        try {
            return Carbon::parse($month . '-01')->format('M Y');
        } catch (\Throwable) {
            return $month;
        }
    }

    private function fetchPlanting($from, $to): array
    {
        $filters = $this->currentReportFilters;
        $records = Planting::with(['farmer', 'barangay', 'crop'])
            ->whereBetween('date_planted', [$from, $to])
            ->when(isset($filters['barangay_id']), fn ($query) => $query->where('barangay_id', $filters['barangay_id']))
            ->when(isset($filters['barangay']), fn ($query) => $query->whereHas('barangay', fn ($relation) => $relation->where('name', $filters['barangay'])))
            ->when(isset($filters['crop_id']), fn ($query) => $query->where('crop_id', $filters['crop_id']))
            ->when(isset($filters['crop']), fn ($query) => $query->whereHas('crop', fn ($relation) => $relation->where('category', $filters['crop'])))
            ->when(isset($filters['crop_variety']), fn ($query) => $query->where('crop_variety', 'like', '%'.$filters['crop_variety'].'%'))
            ->when(isset($filters['growth_status']), fn ($query) => $query->where('status', $filters['growth_status']))
            ->orderBy('date_planted')
            ->get();

        $availableFields = [
            'farmer' => 'Farmer',
            'crop_type' => 'Crop Category',
            'crop_variety' => 'Type / Variety',
            'growth_status' => 'Planting Status',
            'barangay' => 'Farm Location',
            'date_planted' => 'Date Planted',
            'est_harvest' => 'Estimated Harvest',
            'area' => 'Area (ha)',
        ];

        return $this->buildRows(
            $availableFields,
            $records,
            fn ($p, $field) => match ($field) {
                'farmer' => $this->textValue(trim(($p->farmer->first_name ?? '') . ' ' . ($p->farmer->last_name ?? '')), 'Not specified'),
                'crop_type' => $this->textValue($p->crop->category ?? null, 'Unknown Crop'),
                'crop_variety' => $this->textValue($p->crop_variety, 'Unspecified'),
                'growth_status' => $this->textValue($p->status, 'Unspecified'),
                'barangay' => $this->textValue($p->barangay->name ?? null, 'Unknown Barangay'),
                'date_planted' => $this->dateValue($p->date_planted, 'Unknown Date'),
                'est_harvest' => $this->dateValue($p->est_harvest, 'Unknown Date'),
                'area' => $this->measurementValue($p->area, 'ha', '0.00 ha'),
                default => '',
            }
        );
    }

    private function fetchFishery($from, $to): array
    {
        $filters = $this->currentReportFilters;
        $records = FisheryRecord::whereBetween('date', [$from, $to])
            ->when(isset($filters['fishr_id']), fn ($query) => $query->where('fishr_id', $filters['fishr_id']))
            ->when(isset($filters['boat_type']), function ($query) use ($filters) {
                $query->whereIn('fishr_id', function ($sub) use ($filters) {
                    $sub->from('fisherfolks')
                        ->select('system_id')
                        ->where('boat_type', $filters['boat_type']);
                });
            })
            ->when(isset($filters['gear_type']), fn ($query) => $query->where('gear_type', $filters['gear_type']))
            ->when(isset($filters['fishing_area']), fn ($query) => $query->where('fishing_area', 'like', '%' . $filters['fishing_area'] . '%'))
            ->when(isset($filters['catch_species']), fn ($query) => $query->where('catch_species', 'like', '%' . $filters['catch_species'] . '%'))
            ->when(isset($filters['total_yield']), function ($query) use ($filters) {
                [$min, $max] = $this->parseYieldRange($filters['total_yield']);
                if ($min !== null) {
                    $query->where('yield', '>=', $min);
                }
                if ($max !== null) {
                    $query->where('yield', '<=', $max);
                }
            })
            ->orderBy('date')
            ->get();

        $availableFields = [
            'name' => 'Name',
            'boat_name' => 'Boat',
            'gear_type' => 'Gear Type',
            'fishing_area' => 'Fishing Area',
            'catch_species' => 'Species',
            'yield' => 'Yield (kg)',
            'market_value' => 'Market Value (PHP)',
            'hours_spent_fishing' => 'Hours Spent Fishing',
            'date' => 'Date',
        ];

        return $this->buildRows(
            $availableFields,
            $records,
            fn ($r, $field) => match ($field) {
                'name' => $this->textValue($r->name, 'Unknown Fisherfolk'),
                'boat_name' => $this->textValue($r->boat_name, 'No Boat Listed'),
                'gear_type' => $this->textValue($r->gear_type, 'Unspecified'),
                'fishing_area' => $this->textValue($r->fishing_area, 'Unspecified'),
                'catch_species' => $this->textValue($r->catch_species, 'Unspecified'),
                'yield' => $this->measurementValue($r->yield, 'kg', '0.00 kg'),
                'market_value' => $this->numberValue($r->market_value),
                'hours_spent_fishing' => $this->measurementValue($r->hours_spent_fishing, 'hrs', '0.00 hrs'),
                'date' => $this->dateValue($r->date, 'Unknown Date'),
                default => '',
            }
        );
    }

    private function fetchLivestock(): array
    {
        return [
            'headers' => ['Note'],
            'rows' => [['Livestock & Poultry module data is not yet available.']],
        ];
    }

    private function fetchFinancial($from, $to): array
    {
        $filters = $this->currentReportFilters;
        $expenses = Expense::whereBetween('date_incurred', [$from, $to])
            ->when(isset($filters['category']), fn ($query) => $query->where('category', $filters['category']))
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->when(isset($filters['project']), fn ($query) => $query->where('project', 'like', '%' . $filters['project'] . '%'))
            ->orderBy('date_incurred')
            ->get();

        $availableFields = [
            'ref_no' => 'Ref No.',
            'item' => 'Item',
            'category' => 'Category',
            'project' => 'Project',
            'amount' => 'Amount (PHP)',
            'date_incurred' => 'Date',
            'status' => 'Status',
            'remarks' => 'Remarks',
        ];

        $data = $this->buildRows(
            $availableFields,
            $expenses,
            fn ($e, $field) => match ($field) {
                'ref_no' => $this->textValue($e->ref_no, 'No Reference'),
                'item' => $this->textValue($e->item, 'Unnamed Expense'),
                'category' => $this->textValue($e->category, 'Uncategorized'),
                'project' => $this->textValue($e->project, 'Unassigned Project'),
                'amount' => $this->numberValue($e->amount),
                'date_incurred' => $this->dateValue($e->date_incurred, 'Unknown Date'),
                'status' => $this->textValue($e->status, 'Unspecified'),
                'remarks' => $this->textValue($e->remarks, 'No Remarks'),
                default => '',
            }
        );

        $data['total'] = $expenses->sum('amount');

        return $data;
    }

    private function fetchCensus(): array
    {
        if ($this->currentReport?->module === 'Barangay Profile') {
            return $this->fetchBarangayProfile();
        }

        if ($this->currentReport?->module === 'Fisherfolk Registry') {
            return $this->fetchFisherfolkRegistry();
        }

        if ($this->currentReport?->module === 'Cooperative Listings') {
            return $this->fetchCooperativeListings();
        }

        $filters = $this->currentReportFilters;
        $farmers = Farmer::with(['barangay', 'crop'])
            ->when(isset($filters['barangay_id']), fn ($query) => $query->where('barangay_id', $filters['barangay_id']))
            ->when(isset($filters['barangay']), fn ($query) => $query->whereHas('barangay', fn ($relation) => $relation->where('name', $filters['barangay'])))
            ->when(isset($filters['crop_id']), fn ($query) => $query->where('crop_id', $filters['crop_id']))
            ->when(isset($filters['gender']), fn ($query) => $query->where('gender', $filters['gender']))
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->when(isset($filters['is_main_livelihood']), fn ($query) => $query->where('is_main_livelihood', filter_var($filters['is_main_livelihood'], FILTER_VALIDATE_BOOLEAN)))
            ->orderBy('last_name')
            ->get();

        // Crop filters look at every farm of the farmer, not just the first one.
        // "crop" is the crop category (e.g. Industrial Crops) and "crop_variety" is the
        // specific type/variety inside it (e.g. Cacao vs Coffee).
        $cropCategoryIds = isset($filters['crop'])
            ? \App\Models\Crop::where('category', $filters['crop'])->pluck('id')->map(fn ($id) => (string) $id)->all()
            : null;
        $cropType = isset($filters['crop_variety']) ? mb_strtolower(trim($filters['crop_variety'])) : null;
        $hasCropFilter = $cropCategoryIds !== null || ($cropType !== null && $cropType !== '');

        $matchingFarms = function ($farmer) use ($cropCategoryIds, $cropType) {
            $farms = is_array($farmer->farms_list) ? $farmer->farms_list : [];
            if (empty($farms) && $farmer->crop_id) {
                $farms = [['crop_id' => $farmer->crop_id, 'crop_types' => [], 'total_area' => $farmer->total_area]];
            }

            return array_values(array_filter($farms, function ($farm) use ($cropCategoryIds, $cropType) {
                if ($cropCategoryIds !== null && ! in_array((string) ($farm['crop_id'] ?? ''), $cropCategoryIds, true)) {
                    return false;
                }
                if ($cropType !== null && $cropType !== '') {
                    $types = array_map(fn ($t) => mb_strtolower(trim((string) $t)), (array) ($farm['crop_types'] ?? []));
                    if (! in_array($cropType, $types, true)) {
                        return false;
                    }
                }

                return true;
            }));
        };

        if ($hasCropFilter) {
            $farmers = $farmers->filter(fn ($f) => count($matchingFarms($f)) > 0)->values();
        }

        $availableFields = [
            'full_name' => 'Full Name',
            'gender' => 'Sex',
            'civil_status' => 'Civil Status',
            'education' => 'Education',
            'barangay' => 'Residence Barangay',
            'address_details' => 'Address Details',
            'contact_no' => 'Contact No.',
            'primary_crop' => 'Primary Crop',
            'crop_types' => 'Crop Type / Variety',
            'farm_area' => 'Farm Area (ha)',
            'ownership' => 'Ownership',
            'soil_type' => 'Soil Type',
            'status' => 'Status',
        ];

        $data = $this->buildRows(
            $availableFields,
            $farmers,
            fn ($f, $field) => match ($field) {
                'crop_types' => $this->textValue(
                    implode(', ', array_unique(array_merge(...array_map(
                        fn ($farm) => array_map(fn ($t) => trim((string) $t), (array) ($farm['crop_types'] ?? [])),
                        $matchingFarms($f)
                    ) ?: [[]]))),
                    'Unspecified'
                ),
                'full_name' => $this->textValue(trim("{$f->last_name}, {$f->first_name}" . ($f->middle_name ? ' ' . $f->middle_name[0] . '.' : '')), 'Unknown Farmer'),
                'gender' => $this->textValue($f->gender, 'Unspecified'),
                'civil_status' => $this->textValue($f->civil_status, 'Unspecified'),
                'education' => $this->textValue($f->education, 'Unspecified'),
                'barangay' => $this->textValue($f->barangay->name ?? null, 'Unknown Barangay'),
                'address_details' => $this->textValue($f->address_details, 'No Address Details'),
                'contact_no' => $this->textValue($f->contact_no, 'No Contact'),
                'primary_crop' => $this->textValue($f->crop->name ?? $f->crop->category ?? null, 'Unknown Crop'),
                'farm_area' => $this->numberValue(
                    $hasCropFilter
                        ? array_sum(array_map(fn ($farm) => (float) ($farm['total_area'] ?? 0), $matchingFarms($f)))
                        : $f->total_area
                ),
                'ownership' => $this->textValue($f->ownership_type, 'Unspecified'),
                'soil_type' => $this->textValue($f->soil_type, 'Unspecified'),
                'status' => $this->textValue($f->status, 'Unspecified'),
                default => '',
            }
        );

        $data['summary'] = $this->sexSummary($farmers);

        return $data;
    }

    private function fetchFisherfolkRegistry(): array
    {
        $filters = $this->currentReportFilters;
        $fisherfolks = Fisherfolk::with('barangay')
            ->when(isset($filters['barangay_id']), fn ($query) => $query->where('barangay_id', $filters['barangay_id']))
            ->when(isset($filters['barangay']), fn ($query) => $query->whereHas('barangay', fn ($relation) => $relation->where('name', $filters['barangay'])))
            ->when(isset($filters['gender']), fn ($query) => $query->where('gender', $filters['gender']))
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->when(isset($filters['fisher_type']), fn ($query) => $query->where('fisher_type', 'like', '%' . $filters['fisher_type'] . '%'))
            ->orderBy('last_name')
            ->get();

        $availableFields = [
            'full_name' => 'Full Name',
            'gender' => 'Sex',
            'civil_status' => 'Civil Status',
            'education' => 'Education',
            'barangay' => 'Residence Barangay',
            'address_details' => 'Address Details',
            'contact_no' => 'Contact No.',
            'fisher_type' => 'Fisher Type',
            'years_in_fishing' => 'Years in Fishing',
            'status' => 'Status',
        ];

        $data = $this->buildRows(
            $availableFields,
            $fisherfolks,
            fn ($f, $field) => match ($field) {
                'full_name' => $this->textValue(trim("{$f->last_name}, {$f->first_name}" . ($f->middle_name ? ' ' . $f->middle_name[0] . '.' : '')), 'Unknown Fisherfolk'),
                'gender' => $this->textValue($f->gender, 'Unspecified'),
                'civil_status' => $this->textValue($f->civil_status, 'Unspecified'),
                'education' => $this->textValue($f->education, 'Unspecified'),
                'barangay' => $this->textValue($f->barangay->name ?? null, 'Unknown Barangay'),
                'address_details' => $this->textValue($f->address_details, 'No Address Details'),
                'contact_no' => $this->textValue($f->contact_no, 'No Contact'),
                'fisher_type' => $this->textValue($f->fisher_type, 'Unspecified'),
                'years_in_fishing' => $this->measurementValue($f->years_in_fishing, 'yrs', '0.00 yrs'),
                'status' => $this->textValue($f->status, 'Unspecified'),
                default => '',
            }
        );

        $data['summary'] = $this->sexSummary($fisherfolks);

        return $data;
    }

    private function fetchCooperativeListings(): array
    {
        $filters = $this->currentReportFilters;
        $cooperatives = Cooperative::with('barangay')
            ->when(isset($filters['barangay']), fn ($query) => $query->whereHas('barangay', fn ($relation) => $relation->where('name', $filters['barangay'])))
            ->when(isset($filters['org_type']), fn ($query) => $query->where('org_type', $filters['org_type']))
            ->when(isset($filters['type']), fn ($query) => $query->where('type', $filters['type']))
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->orderBy('name')
            ->get();

        // Farmer/Fisherfolk cooperative_id is a JSON array, so group members by cooperative in PHP.
        // Returns [cooperative id => [member name, ...]] sorted by name.
        $memberNames = function ($members) {
            $names = [];
            foreach ($members as $member) {
                $name = trim(preg_replace('/\s+/', ' ', implode(' ', [
                    $member->first_name,
                    $member->middle_name ? mb_substr($member->middle_name, 0, 1) . '.' : '',
                    $member->last_name,
                ])));
                foreach (array_unique(array_map('intval', (array) $member->cooperative_id)) as $id) {
                    $names[$id][] = $name !== '' ? $name : 'Unnamed';
                }
            }
            foreach ($names as &$list) {
                natcasesort($list);
                $list = array_values($list);
            }
            return $names;
        };
        $memberColumns = ['id', 'first_name', 'middle_name', 'last_name', 'cooperative_id'];
        $farmerNames = $memberNames(Farmer::whereNotNull('cooperative_id')->get($memberColumns));
        $fisherfolkNames = $memberNames(Fisherfolk::whereNotNull('cooperative_id')->get($memberColumns));

        // "1. Name\n2. Name ..." — one member per line.
        $numberedList = fn (array $names) => implode("\n", array_map(
            fn ($name, $i) => ($i + 1) . '. ' . $name,
            $names,
            array_keys($names)
        ));

        $listedIds = $cooperatives->pluck('id')->all();
        $totalMembers = fn (array $names) => array_sum(array_map(
            fn ($id) => count($names[$id] ?? []),
            $listedIds
        ));

        $availableFields = [
            'name' => 'Name',
            'org_type' => 'Organization Type',
            'type' => 'Type',
            'registration' => 'Registered With',
            'cda_no' => 'Registration No.',
            'chairman' => 'Chairman',
            'contact_no' => 'Contact No.',
            'barangay' => 'Barangay',
            'address_details' => 'Address Details',
            'farmer_members' => 'Farmer Members',
            'fisherfolk_members' => 'Fisherfolk Members',
            'capital_cbu' => 'Capital Build-up (PHP)',
            'status' => 'Status',
        ];

        $data = $this->buildRows(
            $availableFields,
            $cooperatives,
            fn ($c, $field) => match ($field) {
                'name' => $this->textValue($c->name, 'Unnamed Cooperative'),
                'org_type' => $this->textValue($c->org_type, 'Unspecified'),
                'type' => $this->textValue($c->type, 'Unspecified'),
                'registration' => $this->textValue($c->registration, 'Not Available'),
                'cda_no' => $this->textValue($c->cda_no, 'Not Available'),
                'chairman' => $this->textValue($c->chairman, 'Not Available'),
                'contact_no' => $this->textValue($c->contact_no, 'No Contact'),
                'barangay' => $this->textValue($c->barangay->name ?? null, 'Unknown Barangay'),
                'address_details' => $this->textValue($c->address_details, 'No Address Details'),
                'farmer_members' => $numberedList($farmerNames[$c->id] ?? []) ?: 'No Farmer Members',
                'fisherfolk_members' => $numberedList($fisherfolkNames[$c->id] ?? []) ?: 'No Fisherfolk Members',
                'capital_cbu' => $this->numberValue($c->capital_cbu),
                'status' => $this->textValue($c->status, 'Unspecified'),
                default => '',
            }
        );

        // Member counts shown above the table (the columns list the names).
        $data['stats'] = [
            ['label' => 'Cooperatives', 'value' => $cooperatives->count()],
            ['label' => 'Farmer Members', 'value' => $totalMembers($farmerNames)],
            ['label' => 'Fisherfolk Members', 'value' => $totalMembers($fisherfolkNames)],
        ];

        return $data;
    }

    private function fetchBarangayProfile(): array
    {
        $filters = $this->currentReportFilters;

        $profiles = \App\Models\Barangay::query()
            ->when(isset($filters['barangay']), fn ($query) => $query->where('name', $filters['barangay']))
            ->orderBy('name')
            ->get();

        $availableFields = [
            'barangay' => 'Barangay',
            'population' => 'Population',
            'households' => 'Households',
            'primary_livelihood' => 'Primary Livelihood',
            'registered_farmers' => 'Registered Farmers',
            'registered_fisherfolk' => 'Registered Fisherfolk',
        ];

        return $this->buildRows(
            $availableFields,
            $profiles,
            fn ($b, $field) => match ($field) {
                'barangay' => $this->textValue($b->name, 'Unknown Barangay'),
                'population' => $this->numberValue($b->population ?? 0, 0),
                'households' => $this->numberValue($b->households ?? 0, 0),
                'primary_livelihood' => $this->textValue($b->type, 'Not Available'),
                'registered_farmers' => (string) Farmer::where('barangay_id', $b->id)->count(),
                'registered_fisherfolk' => (string) Fisherfolk::where('barangay_id', $b->id)->count(),
                default => '',
            }
        );
    }

    private function fetchInventory(): array
    {
        $filters = $this->currentReportFilters;
        $items = Inventory::orderBy('name')
            ->when(isset($filters['category']), fn ($query) => $query->where('category', $filters['category']))
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->when(isset($filters['commodity']), fn ($query) => $query->where('commodity', 'like', '%' . $filters['commodity'] . '%'))
            ->when(isset($filters['year']), fn ($query) => $query->where('year', $filters['year']))
            ->get();

        $availableFields = [
            'name' => 'Item Name',
            'commodity' => 'Commodity',
            'category' => 'Category',
            'sku' => 'SKU',
            'batch' => 'Batch',
            'stock' => 'Stock',
            'unit' => 'Unit',
            'expiration_date' => 'Expiration Date',
            'status' => 'Status',
            'year' => 'Year',
        ];

        return $this->buildRows(
            $availableFields,
            $items,
            fn ($i, $field) => match ($field) {
                'name' => $this->textValue($i->name, 'Unnamed Item'),
                'commodity' => $this->textValue($i->commodity, 'Unspecified'),
                'category' => $this->textValue($i->category, 'Uncategorized'),
                'sku' => $this->textValue($i->sku, 'No SKU'),
                'batch' => $this->textValue($i->batch, 'No Batch'),
                'stock' => $this->numberValue($i->stock),
                'unit' => $this->textValue($i->unit, 'Unspecified'),
                'expiration_date' => $this->dateValue($i->expiration_date, 'No Expiration'),
                'status' => $this->textValue($i->status, 'Unspecified'),
                'year' => $this->textValue($i->year, 'Unknown Year'),
                default => '',
            }
        );
    }

    private function normalizeFilters(?array $filters): array
    {
        return collect($filters ?? [])
            ->mapWithKeys(function ($value, $key) {
                $normalizedKey = match ($key) {
                    'crop_type' => 'crop',
                    default => $key,
                };

                return [$normalizedKey => $value];
            })
            ->filter(fn ($value) => $value !== null && $value !== '')
            ->all();
    }

    private function selectedFields(array $availableFields): array
    {
        if (!$this->currentReport || empty($this->currentReport->selected_fields)) {
            return array_keys($availableFields);
        }

        $selected = array_values(array_filter(
            $this->currentReport->selected_fields,
            fn ($field) => array_key_exists($field, $availableFields)
        ));

        return empty($selected) ? array_keys($availableFields) : $selected;
    }

    private function buildRows(array $availableFields, iterable $items, callable $resolver): array
    {
        $selectedFields = $this->selectedFields($availableFields);
        $headers = array_map(fn ($field) => $availableFields[$field], $selectedFields);
        $rows = collect($items)->map(function ($item) use ($selectedFields, $resolver) {
            return array_map(fn ($field) => $resolver($item, $field), $selectedFields);
        })->toArray();

        return compact('headers', 'rows');
    }

    private function fetchByModule(Report $report): array
    {
        return match ($report->module) {
            'Harvest Records' => $this->fetchProduction($report->period_from, $report->period_to),
            'Planting Records' => $this->fetchPlanting($report->period_from, $report->period_to),
            'City Plant Nursery Production Records' => $this->fetchNurseryProduction($report->period_from, $report->period_to),
            'Fish Catch Data' => $this->fetchFishery($report->period_from, $report->period_to),
            'Farmer Registry' => $this->fetchCensus(),
            'Fisherfolk Registry' => $this->fetchFisherfolkRegistry(),
            'Cooperative Listings' => $this->fetchCooperativeListings(),
            'Expense Summary', 'Program Expenditures', 'Budget Utilization' => $this->fetchFinancial($report->period_from, $report->period_to),
            'Barangay Profile' => $this->fetchBarangayProfile(),
            default => ['headers' => [], 'rows' => []],
        };
    }

    private function parseYieldRange(string $range): array
    {
        $normalized = trim($range);

        return match ($normalized) {
            '0-50 kg' => [0, 50],
            '51-100 kg' => [51, 100],
            '101-250 kg' => [101, 250],
            '251-500 kg' => [251, 500],
            '500+ kg' => [500, null],
            default => [null, null],
        };
    }

    private function resolveModuleDateRange(string $type, string $module): array
    {
        $byModule = match ($module) {
            'Harvest Records' => $this->dateRangeFromModel(Harvest::query(), 'dateHarvested'),
            'Planting Records' => $this->dateRangeFromModel(Planting::query(), 'date_planted'),
            'City Plant Nursery Production Records' => $this->nurseryProductionDateRange(),
            'Fish Catch Data' => $this->dateRangeFromModel(FisheryRecord::query(), 'date'),
            'Expense Summary', 'Program Expenditures', 'Budget Utilization' => $this->dateRangeFromModel(Expense::query(), 'date_incurred'),
            'Farmer Registry' => $this->dateRangeFromModel(Farmer::query(), 'created_at'),
            'Fisherfolk Registry' => $this->dateRangeFromModel(Fisherfolk::query(), 'created_at'),
            'Cooperative Listings' => $this->dateRangeFromModel(Cooperative::query(), 'created_at'),
            'Barangay Profile' => $this->dateRangeFromModel(\App\Models\Barangay::query(), 'created_at'),
            'Equipment Status', 'Supply Inventory', 'Distribution Records' => $this->dateRangeFromModel(Inventory::query(), 'created_at'),
            default => [null, null],
        };

        if ($byModule[0] && $byModule[1]) {
            return $byModule;
        }

        return match ($type) {
            'Production' => $this->dateRangeFromModel(Harvest::query(), 'dateHarvested'),
            'Fishery' => $this->dateRangeFromModel(FisheryRecord::query(), 'date'),
            'Financial' => $this->dateRangeFromModel(Expense::query(), 'date_incurred'),
            'Census' => $this->dateRangeFromModel(Farmer::query(), 'created_at'),
            'Inventory' => $this->dateRangeFromModel(Inventory::query(), 'created_at'),
            default => [null, null],
        };
    }

    private function dateRangeFromModel($query, string $column): array
    {
        $from = (clone $query)->whereNotNull($column)->min($column);
        $to = (clone $query)->whereNotNull($column)->max($column);

        return [
            $this->normalizeDateBoundary($from),
            $this->normalizeDateBoundary($to),
        ];
    }

    private function nurseryProductionDateRange(): array
    {
        $nurseryRange = $this->dateRangeFromModel(NurseryRecord::query(), 'record_date');
        $inventoryRange = $this->dateRangeFromModel(
            Inventory::query()->where(function ($query) {
                $query->where('category', 'City Plant Nursery Production')
                    ->orWhere('commodity', 'City Plant Nursery Production')
                    ->orWhere('remarks', 'like', '%City Plant Nursery Production%');
            }),
            'created_at'
        );

        $dates = array_values(array_filter([...$nurseryRange, ...$inventoryRange]));
        if (empty($dates)) {
            return [null, null];
        }

        sort($dates);

        return [$dates[0], $dates[count($dates) - 1]];
    }

    private function normalizeDateBoundary(mixed $value): ?string
    {
        if (empty($value)) {
            return null;
        }

        return Carbon::parse($value)->format('Y-m-d');
    }

    private function sexSummary(iterable $items): array
    {
        $collection = collect($items);

        return [
            'male_count' => $collection->filter(fn ($item) => strcasecmp((string) ($item->gender ?? ''), 'Male') === 0)->count(),
            'female_count' => $collection->filter(fn ($item) => strcasecmp((string) ($item->gender ?? ''), 'Female') === 0)->count(),
        ];
    }
}
