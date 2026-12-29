<?php

namespace App\Http\Controllers\API\V1;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\PlantInfo;
use App\Models\TelemetryPow;
use App\Models\TelemetryDailyTkwh;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class PlantInfoController extends BaseController
{
    /**
     * GET /api/v1/plants
     * List plants with filters + pagination
     */
    public function index($id)
    {
        $limit = request('limit', 20);
        $page  = max((int) request('page', 1), 1);
        // $search = request('search');

        // 1. FETCH CURSOR FOR PAGE
        $cursorKey = "pi_cursor_map:{$id}:p{$page}";
        $cursor = Cache::get($cursorKey, 0);

        // 2. FETCH DATA FOR THIS PAGE (KEYSET)
        $rows = DB::table('plant_infos')
            ->select([
                'id','plant_no','plant_name','capacity','acpower',
                'eday','etot','kpi','month_power','year_power',
                'remark1','date','watch','time','plantstate'
            ])
            ->where('user_id', $id)
            ->when($cursor > 0, fn($q) => $q->where('id', '>', $cursor))
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->map(fn($r) => (array) $r);

        // 3. STORE CURSOR FOR NEXT PAGE
        $nextCursor = $rows->last()['id'] ?? null;
        Cache::put("pi_cursor_map:{$id}:p" . ($page + 1), $nextCursor, 3600);

        // 4. TOTAL COUNT (CACHED)
        $totalRows = Cache::remember("pi_total_{$id}", 300, function () use ($id) {
            return DB::table('plant_infos')->where('user_id', $id)->count();
        });

        $totalPages = ceil($totalRows / $limit);

        return $this->sendResponse([
            'plants' => $rows,
            'pagination' => [
                'page'        => $page,
                'limit'       => $limit,
                'total_rows'  => $totalRows,
                'total_pages' => $totalPages,
                'next_page'   => $page < $totalPages ? $page + 1 : null,
                'prev_page'   => $page > 1 ? $page - 1 : null,
            ]
        ], 'Plant list fetched');
    }




    /**
     * GET /api/v1/plants/{id}
     * Show single plant entry
     */
    public function show($id)
    {
        // $plant = PlantInfo::find($id);

        $plant = PlantInfo::where('plant_no',$id)->first();

        if (!$plant) {
            return $this->sendError('Plant not found', [], 400);
        }

        return $this->sendResponse([
            'plants' => $plant,
        ], 'Plant fetched successfully');
    }

    public function byDay(Request $request)
    {
        $request->validate([
            'startTime' => 'required|date',
            'plantId'   => 'required|integer',
            'atun'      => 'required|string',
            'atpd'      => 'required|string',
        ]);

        $client = Client::where('username', $request->atun)
            ->where('password', $request->atpd)
            ->first();

        if (!$client) {
            return $this->sendError('Client not found', [], 400);
        }

        $plant = PlantInfo::where('user_id', $client->id)
            ->where('plant_no', $request->plantId)
            ->first();

        if (!$plant || empty($plant->atun) || empty($plant->atpd)) {
            return $this->sendError('Plant credentials not found for this user', [], 400);
        }

        try {
            if ($client->server_flag == 0) {
                $response = Http::withOptions([
                    'verify' => false,
                ])
                ->timeout(20)
                ->get(
                    'https://www.aotaisolarcloud.com/ATSolarInfo/appcanPlantStatisticsByDay.action',
                    [
                        'startTime' => $request->startTime,
                        'plantId'   => $request->plantId,
                        'atun'      => $request->atun,
                        'atpd'      => $request->atpd,
                    ]
                );

                if (!$response->successful()) {
                    return $this->sendError('Aotai API failed', [], 400);
                }

                return $this->sendResponse([
                    'byday' => $response->json(),
                ], 'Plant fetched successfully');
            }

            if ($client->server_flag == 1) {
                $records = TelemetryPow::where('plant_id', $plant->id)
                    ->where('record_datetime', $request->startTime)
                    ->orderBy('record_datetime')
                    ->get();

                $dailyRecords = TelemetryDailyTkwh::where('plant_id', $plant->id)
                    ->where('record_date', $request->startTime)
                    ->orderBy('record_date')
                    ->first();

                $catisticsDataByDayList = $records->map(function ($record) {
                    return [
                        'acMomentaryPower' => (string) ($record->pow ?? '0.0'),
                        'irradiation'      => '0',
                        'recordTime'       => $record->record_time ?? substr($record->record_datetime, 11, 8),
                    ];
                });

                return $this->sendResponse([
                    'byday' => [
                        'catisticsDataByDayList' => $catisticsDataByDayList,
                        'eday'                   => (float) ($dailyRecords->tkwh ?? 0),
                    ],
                ], 'Plant fetched successfully');
            }

            return $this->sendError('Invalid server flag', [], 400);

        } catch (\Throwable $e) {
            return $this->sendError('Plant not found', [$e->getMessage()], 400);
        }
    }

    public function byMonth(Request $request)
    {
        $request->validate([
            'startTime' => 'required|date',
            'plantId'   => 'required|integer',
            'atun'      => 'required|string',
            'atpd'      => 'required|string',
        ]);

        $client = Client::where('username', $request->atun)
            ->where('password', $request->atpd)
            ->first();

        if (!$client) {
            return $this->sendError('Client not found', [], 400);
        }

        $plant = PlantInfo::where('user_id', $client->id)
            ->where('plant_no', $request->plantId)
            ->first();

        if (!$plant || empty($plant->atun) || empty($plant->atpd)) {
            return $this->sendError('Plant credentials not found for this user', [], 400);
        }

        try {
            if ($client->server_flag == 0) {
                $response = Http::withOptions([
                    'verify' => false,
                ])
                ->timeout(20)
                ->get(
                    'https://www.aotaisolarcloud.com/ATSolarInfo/appcanPlantStatisticsByMonth.action',
                    [
                        'startTime' => $request->startTime,
                        'plantId'   => $request->plantId,
                        'atun'      => $request->atun,
                        'atpd'      => $request->atpd,
                    ]
                );

                if (!$response->successful()) {
                    return $this->sendError('Aotai API failed', [], 400);
                }

                return $this->sendResponse([
                    'bymonth' => $response->json(),
                ], 'Plant fetched successfully');
            }

            if ($client->server_flag == 1) {
                $month = \Carbon\Carbon::parse($request->startTime);
                $daysInMonth = $month->daysInMonth;

                $dailyRecords = TelemetryDailyTkwh::where('plant_id', $plant->id)
                    ->whereYear('record_date', $month->year)
                    ->whereMonth('record_date', $month->month)
                    ->orderBy('record_date')
                    ->get()
                    ->keyBy(function ($item) {
                        return (int) $item->record_date->format('d');
                    });

                $catisticsDataByMonthList = [];
                for ($day = 1; $day <= $daysInMonth; $day++) {
                    $catisticsDataByMonthList[] = [
                        'power'      => (string) ($dailyRecords[$day]->tkwh ?? '0.0'),
                        'recordTime' => (string) $day,
                    ];
                }

                return $this->sendResponse([
                    'bymonth' => [
                        'catisticsDataByMonthList' => $catisticsDataByMonthList,
                    ],
                ], 'Plant fetched successfully');
            }

            return $this->sendError('Invalid server flag', [], 400);

        } catch (\Throwable $e) {
            return $this->sendError('Plant not found', [$e->getMessage()], 400);
        }
    }

    public function byYear(Request $request)
    {
        $request->validate([
            'startTime' => 'required',
            'plantId'   => 'required|integer',
            'atun'      => 'required|string',
            'atpd'      => 'required|string',
        ]);

        $client = Client::where('username', $request->atun)
            ->where('password', $request->atpd)
            ->first();

        if (!$client) {
            return $this->sendError('Client not found', [], 400);
        }

        $plant = PlantInfo::where('user_id', $client->id)
            ->where('plant_no', $request->plantId)
            ->first();

        if (!$plant || empty($plant->atun) || empty($plant->atpd)) {
            return $this->sendError('Plant credentials not found for this user', [], 400);
        }

        try {
            if ($client->server_flag == 0) {
                $response = Http::withOptions([
                    'verify' => false,
                ])
                ->timeout(20)
                ->get(
                    'https://www.aotaisolarcloud.com/ATSolarInfo/appcanPlantStatisticsByYear.action',
                    [
                        'startTime' => $request->startTime,
                        'plantId'   => $request->plantId,
                        'atun'      => $request->atun,
                        'atpd'      => $request->atpd,
                    ]
                );

                if (!$response->successful()) {
                    return $this->sendError('Aotai API failed', [], 400);
                }

                return $this->sendResponse([
                    'byyear' => $response->json(),
                ], 'Plant fetched successfully');
            }

            if ($client->server_flag == 1) {
                $year = (int) $request->startTime;

                $monthlyRecords = TelemetryDailyTkwh::where('plant_id', $plant->id)
                    ->whereYear('record_date', $year)
                    ->selectRaw('MONTH(record_date) as month, SUM(tkwh) as total_tkwh')
                    ->groupBy('month')
                    ->orderBy('month')
                    ->get()
                    ->keyBy('month');

                $catisticsDataByYearList = [];
                for ($month = 1; $month <= 12; $month++) {
                    $catisticsDataByYearList[] = [
                        'power'      => (string) ($monthlyRecords[$month]->total_tkwh ?? '0.0'),
                        'recordTime' => (string) $month,
                    ];
                }

                return $this->sendResponse([
                    'byyear' => [
                        'catisticsDataByYearList' => $catisticsDataByYearList,
                    ],
                ], 'Plant fetched successfully');
            }

            return $this->sendError('Invalid server flag', [], 400);

        } catch (\Throwable $e) {
            return $this->sendError('Plant not found', [$e->getMessage()], 400);
        }
    }

    public function byTotal(Request $request)
    {
        $request->validate([
            'startTime' => 'required',
            'plantId'   => 'required|integer',
            'atun'      => 'required|string',
            'atpd'      => 'required|string',
        ]);

        $client = Client::where('username', $request->atun)
            ->where('password', $request->atpd)
            ->first();

        if (!$client) {
            return $this->sendError('Client not found', [], 400);
        }

        $plant = PlantInfo::where('user_id', $client->id)
            ->where('plant_no', $request->plantId)
            ->first();

        if (!$plant || empty($plant->atun) || empty($plant->atpd)) {
            return $this->sendError('Plant credentials not found for this user', [], 400);
        }

        try {
            if ($client->server_flag == 0) {
                $response = Http::withOptions([
                    'verify' => false,
                ])
                ->timeout(20)
                ->get(
                    'https://www.aotaisolarcloud.com/ATSolarInfo/requestPlantEnergyList.action',
                    [
                        'plantId'   => $request->plantId,
                        'atun'      => $request->atun,
                        'atpd'      => $request->atpd,
                    ]
                );

                if (!$response->successful()) {
                    return $this->sendError('Aotai API failed', [], 400);
                }

                return $this->sendResponse([
                    'bytotal' => $response->json(),
                ], 'Plant fetched successfully');
            }

            if ($client->server_flag == 1) {
                $yearlyRecords = TelemetryDailyTkwh::where('plant_id', $plant->id)
                    ->selectRaw('YEAR(record_date) as year, SUM(tkwh) as total_tkwh')
                    ->groupBy('year')
                    ->orderBy('year')
                    ->get()
                    ->keyBy('year');

                $startYear = 2014;
                $currentYear = (int) date('Y');
                $plantEnergyList = [];

                for ($year = $startYear; $year <= $currentYear; $year++) {
                    $plantEnergyList[] = [
                        'power'      => (string) ($yearlyRecords[$year]->total_tkwh ?? '0.0'),
                        'recordTime' => (string) $year,
                    ];
                }

                return $this->sendResponse([
                    'bytotal' => [
                        'aotaipd'          => null,
                        'aotaiun'          => null,
                        'message'          => 'Get success',
                        'plantEnergyList'  => $plantEnergyList,
                        'rc'               => 0,
                        'yearCount'        => count($plantEnergyList),
                    ],
                ], 'Plant fetched successfully');
            }

            return $this->sendError('Invalid server flag', [], 400);

        } catch (\Throwable $e) {
            return $this->sendError('Plant not found', [$e->getMessage()], 400);
        }
    }

    public function frontendIndex($id)
    {
        $limit = request('limit', 20);
        $page  = max((int) request('page', 1), 1);
        $search = request('search');
        $watchlistFlag = request('watchlist_flag');

        // 1. FETCH CURSOR FOR PAGE
        $cursorKey = "pi_cursor_map:{$id}:p{$page}";
        $cursor = Cache::get($cursorKey, 0);

        // $user = Auth::user();

        // $companyId = [$id];
        // if ($user->user_flag == 1 && !is_null($user->qbits_company_code) && $user->qbits_company_code !== '') {
        //     $companyId = Client::where('qbits_company_code', $user->qbits_company_code)
        //         ->pluck('id')
        //         ->all();
        // }

        // 2. FETCH DATA FOR THIS PAGE (KEYSET)
        $query = DB::table('plant_infos')
            ->select([
                'id','plant_no','plant_name','capacity','acpower',
                'eday','etot','kpi','month_power','year_power',
                'remark1','date','watch','time','plantstate',
                'azimuth','tilt','on_grid_date','owner_phone',
                'admin_phone','installer_phone','no_of_panel',
                'panel_watt_peak','watchlist_flag'
            ])
            ->where('user_id', $id)
            ->when($search, fn($q) => $q->where('plant_name', 'like', "%{$search}%"))
            ->when($watchlistFlag !== null, fn($q) => $q->where('watchlist_flag', $watchlistFlag))
            ->when($cursor > 0, fn($q) => $q->where('id', '>', $cursor))
            ->orderBy('id')
            ->limit($limit);

        $rows = $query->get()->map(fn($r) => (array) $r);

        // 3. STORE CURSOR FOR NEXT PAGE
        $nextCursor = $rows->last()['id'] ?? null;
        Cache::put("pi_cursor_map:{$id}:p" . ($page + 1), $nextCursor, 3600);

        // 4. TOTAL COUNT (CACHED)
        $totalRows = Cache::remember("pi_total_{$id}" . ($search ? "_search_{$search}" : '') . ($watchlistFlag !== null ? "_watchlist_{$watchlistFlag}" : ''), 300, function () use ($id, $search, $watchlistFlag) {
            $query = DB::table('plant_infos')->where('user_id', $id);
            if ($search) {
                $query->where('plant_name', 'like', "%{$search}%");
            }
            if ($watchlistFlag !== null) {
                $query->where('watchlist_flag', $watchlistFlag);
            }
            return $query->count();
        });

        $totalPages = ceil($totalRows / $limit);

        return $this->sendResponse([
            'plants' => $rows,
            'pagination' => [
                'page'        => $page,
                'limit'       => $limit,
                'total_rows'  => $totalRows,
                'total_pages' => $totalPages,
                'next_page'   => $page < $totalPages ? $page + 1 : null,
                'prev_page'   => $page > 1 ? $page - 1 : null,
            ]
        ], 'Plant list fetched');
    }

    public function frontendShow($id)
    {
        // $plant = PlantInfo::find($id);
        $user = Auth::user();

        $query = PlantInfo::where('plant_no', $id);

        if ($user->user_flag != 1) {
            $query->where('atun', $user->username);
        }

        $plant = $query->first();

        if (!$plant) {
            return $this->sendError('Plant not found', [], 400);
        }

        return $this->sendResponse([
            'plants' => $plant,
        ], 'Plant fetched successfully');
    }

    public function updatePlantInfo(Request $request, $id)
    {
        try {
            $validated = $request->validate([
                'azimuth'        => 'nullable|string|max:255',
                'tilt'           => 'nullable|string|max:255',
                'on_grid_date'   => 'nullable|date',
                'owner_phone'    => 'nullable|string|max:20',
                'admin_phone'    => 'nullable|string|max:20',
                'installer_phone'=> 'nullable|string|max:20',
                'no_of_panel'    => 'nullable|integer',
                'panel_watt_peak'=> 'nullable|integer',
                'watchlist_flag' => 'nullable|boolean',
            ]);

            $plant = PlantInfo::where('plant_no', $id)->first();

            if (!$plant) {
                return $this->sendError('Plant not found', [], 404);
            }

            $plant->update($validated);

            return $this->sendResponse([
                'plant' => $plant,
            ], 'Plant information updated successfully');

        } catch (ValidationException $e) {
            return $this->sendError('Validation failed', $e->errors(), 400);
        } catch (\Throwable $e) {
            return $this->sendError('Failed to update plant information', [$e->getMessage()], 500);
        }
    }

    public function frontendByDay(Request $request)
    {
        $request->validate([
            'startTime' => 'required|date',
            'plantId'   => 'required|integer',
            'atun'      => 'required|string',
            'atpd'      => 'required|string',
        ]);

        $client = Client::where('username', $request->atun)
            ->where('password', $request->atpd)
            ->first();

        if (!$client) {
            return $this->sendError('Client not found', [], 400);
        }

        $plant = PlantInfo::where('user_id', $client->id)
            ->where('plant_no', $request->plantId)
            ->first();

        if (!$plant || empty($plant->atun) || empty($plant->atpd)) {
            return $this->sendError('Plant credentials not found for this user', [], 400);
        }

        try {
            if ($client->server_flag == 0) {
                $response = Http::withOptions([
                    'verify' => false,
                ])
                ->timeout(20)
                ->get(
                    'https://www.aotaisolarcloud.com/ATSolarInfo/appcanPlantStatisticsByDay.action',
                    [
                        'startTime' => $request->startTime,
                        'plantId'   => $request->plantId,
                        'atun'      => $request->atun,
                        'atpd'      => $request->atpd,
                    ]
                );

                if (!$response->successful()) {
                    return $this->sendError('Aotai API failed', [], 400);
                }

                return $this->sendResponse([
                    'byday' => $response->json(),
                ], 'Plant fetched successfully');
            }

            if ($client->server_flag == 1) {
                $records = TelemetryPow::where('plant_id', $plant->id)
                    ->whereDate('record_datetime', $request->startTime)
                    ->orderBy('record_datetime')
                    ->get();

                $dailyRecords = TelemetryDailyTkwh::where('plant_id', $plant->id)
                    ->where('record_date', $request->startTime)
                    ->orderBy('record_date')
                    ->first();

                $catisticsDataByDayList = $records->map(function ($record) {
                    return [
                        'acMomentaryPower' => (string) ($record->pow ?? '0.0'),
                        'irradiation'      => '0',
                        'recordTime'       => $record->record_time ?? substr($record->record_datetime, 11, 8),
                    ];
                });

                return $this->sendResponse([
                    'byday' => [
                        'catisticsDataByDayList' => $catisticsDataByDayList,
                        'eday'                   => (float) ($dailyRecords->tkwh ?? 0),
                    ],
                ], 'Plant fetched successfully');
            }

            return $this->sendError('Invalid server flag', [], 400);

        } catch (\Throwable $e) {
            return $this->sendError('Plant not found', [$e->getMessage()], 400);
        }
    }

    public function frontendByDayCompany(Request $request)
    {
        $request->validate([
            'startTime' => 'required|date',
        ]);

        try {
            // if ($client->server_flag == 1) {
                $user = Auth::user();

                $companyId = [$user->id];
                if ($user->user_flag == 1 && !is_null($user->qbits_company_code) && $user->qbits_company_code !== '') {
                    $companyId = Client::where('qbits_company_code', $user->qbits_company_code)
                        ->pluck('id')
                        ->all();
                }
                $records = TelemetryPow::whereIn('user_id', $companyId)
                    ->where('record_datetime', $request->startTime)
                    ->orderBy('record_datetime')
                    ->get();

                $dailyRecords = TelemetryDailyTkwh::whereIn('user_id', $companyId)
                    ->where('record_date', $request->startTime)
                    ->orderBy('record_date')
                    ->get();

                $catisticsDataByDayList = $records->groupBy(function ($record) {
                    return $record->record_time ?? substr($record->record_datetime, 11, 8);
                })->map(function ($group) {
                    return [
                        'acMomentaryPower' => (string) ($group->sum('pow') ?? '0.0'),
                        'irradiation'      => '0',
                        'recordTime'       => $group->first()->record_time ?? substr($group->first()->record_datetime, 11, 8),
                    ];
                })->values();

                $totalEday = $dailyRecords->sum('tkwh');

                return $this->sendResponse([
                    'byday' => [
                        'catisticsDataByDayList' => $catisticsDataByDayList,
                        'eday'                   => (float) ($totalEday ?? 0),
                    ],
                ], 'Plant fetched successfully');
            // }

            return $this->sendError('Invalid server flag', [], 400);

        } catch (\Throwable $e) {
            return $this->sendError('Plant not found', [$e->getMessage()], 400);
        }
    }

    public function frontendByMonthCompany(Request $request)
    {
        $request->validate([
            'startTime' => 'required|date',
        ]);

        try {
            $user = Auth::user();

            $companyId = [$user->id];
            if ($user->user_flag == 1 && !is_null($user->qbits_company_code) && $user->qbits_company_code !== '') {
                $companyId = Client::where('qbits_company_code', $user->qbits_company_code)
                    ->pluck('id')
                    ->all();
            }

            $month = \Carbon\Carbon::parse($request->startTime);
            $daysInMonth = $month->daysInMonth;

            $dailyRecords = TelemetryDailyTkwh::whereIn('user_id', $companyId)
                ->whereYear('record_date', $month->year)
                ->whereMonth('record_date', $month->month)
                ->orderBy('record_date')
                ->get();

            $groupedRecords = $dailyRecords->groupBy(function ($item) {
                return (int) $item->record_date->format('d');
            });

            $catisticsDataByMonthList = [];
            for ($day = 1; $day <= $daysInMonth; $day++) {
                $dayRecords = $groupedRecords->get($day, collect());
                $catisticsDataByMonthList[] = [
                    'power'      => (string) ($dayRecords->sum('tkwh') ?? '0.0'),
                    'recordTime' => (string) $day,
                ];
            }

            return $this->sendResponse([
                'bymonth' => [
                    'catisticsDataByMonthList' => $catisticsDataByMonthList,
                ],
            ], 'Plant fetched successfully');

        } catch (\Throwable $e) {
            return $this->sendError('Plant not found', [$e->getMessage()], 400);
        }
    }

    public function frontendByYearCompany(Request $request)
    {
        $request->validate([
            'startTime' => 'required',
        ]);

        try {
            $user = Auth::user();

            $companyId = [$user->id];
            if ($user->user_flag == 1 && !is_null($user->qbits_company_code) && $user->qbits_company_code !== '') {
                $companyId = Client::where('qbits_company_code', $user->qbits_company_code)
                    ->pluck('id')
                    ->all();
            }

            $year = (int) $request->startTime;

            $monthlyRecords = TelemetryDailyTkwh::whereIn('user_id', $companyId)
                ->whereYear('record_date', $year)
                ->selectRaw('MONTH(record_date) as month, SUM(tkwh) as total_tkwh')
                ->groupBy('month')
                ->orderBy('month')
                ->get()
                ->keyBy('month');

            $catisticsDataByYearList = [];
            for ($month = 1; $month <= 12; $month++) {
                $catisticsDataByYearList[] = [
                    'power'      => (string) ($monthlyRecords[$month]->total_tkwh ?? '0.0'),
                    'recordTime' => (string) $month,
                ];
            }

            return $this->sendResponse([
                'byyear' => [
                    'catisticsDataByYearList' => $catisticsDataByYearList,
                ],
            ], 'Plant fetched successfully');

        } catch (\Throwable $e) {
            return $this->sendError('Plant not found', [$e->getMessage()], 400);
        }
    }

    public function frontendByTotalCompany(Request $request)
    {
        try {
            $user = Auth::user();

            $companyId = [$user->id];
            if ($user->user_flag == 1 && !is_null($user->qbits_company_code) && $user->qbits_company_code !== '') {
                $companyId = Client::where('qbits_company_code', $user->qbits_company_code)
                    ->pluck('id')
                    ->all();
            }

            $yearlyRecords = TelemetryDailyTkwh::whereIn('user_id', $companyId)
                ->selectRaw('YEAR(record_date) as year, SUM(tkwh) as total_tkwh')
                ->groupBy('year')
                ->orderBy('year')
                ->get()
                ->keyBy('year');

            $startYear = 2014;
            $currentYear = (int) date('Y');
            $plantEnergyList = [];

            for ($year = $startYear; $year <= $currentYear; $year++) {
                $plantEnergyList[] = [
                    'power'      => (string) ($yearlyRecords[$year]->total_tkwh ?? '0.0'),
                    'recordTime' => (string) $year,
                ];
            }

            return $this->sendResponse([
                'bytotal' => [
                    'plantEnergyList' => $plantEnergyList,
                ],
            ], 'Plant fetched successfully');

        } catch (\Throwable $e) {
            return $this->sendError('Plant not found', [$e->getMessage()], 400);
        }
    }

    public function frontendByMonth(Request $request)
    {
        $request->validate([
            'startTime' => 'required|date',
            'plantId'   => 'required|integer',
            'atun'      => 'required|string',
            'atpd'      => 'required|string',
        ]);

        $client = Client::where('username', $request->atun)
            ->where('password', $request->atpd)
            ->first();

        if (!$client) {
            return $this->sendError('Client not found', [], 400);
        }

        $plant = PlantInfo::where('user_id', $client->id)
            ->where('plant_no', $request->plantId)
            ->first();

        if (!$plant || empty($plant->atun) || empty($plant->atpd)) {
            return $this->sendError('Plant credentials not found for this user', [], 400);
        }

        try {
            if ($client->server_flag == 0) {
                $response = Http::withOptions([
                    'verify' => false,
                ])
                ->timeout(20)
                ->get(
                    'https://www.aotaisolarcloud.com/ATSolarInfo/appcanPlantStatisticsByMonth.action',
                    [
                        'startTime' => $request->startTime,
                        'plantId'   => $request->plantId,
                        'atun'      => $request->atun,
                        'atpd'      => $request->atpd,
                    ]
                );

                if (!$response->successful()) {
                    return $this->sendError('Aotai API failed', [], 400);
                }

                return $this->sendResponse([
                    'bymonth' => $response->json(),
                ], 'Plant fetched successfully');
            }

            if ($client->server_flag == 1) {
                $month = \Carbon\Carbon::parse($request->startTime);
                $daysInMonth = $month->daysInMonth;

                $dailyRecords = TelemetryDailyTkwh::where('plant_id', $plant->id)
                    ->whereYear('record_date', $month->year)
                    ->whereMonth('record_date', $month->month)
                    ->orderBy('record_date')
                    ->get()
                    ->keyBy(function ($item) {
                        return (int) $item->record_date->format('d');
                    });

                $catisticsDataByMonthList = [];
                for ($day = 1; $day <= $daysInMonth; $day++) {
                    $catisticsDataByMonthList[] = [
                        'power'      => (string) ($dailyRecords[$day]->tkwh ?? '0.0'),
                        'recordTime' => (string) $day,
                    ];
                }

                return $this->sendResponse([
                    'bymonth' => [
                        'catisticsDataByMonthList' => $catisticsDataByMonthList,
                    ],
                ], 'Plant fetched successfully');
            }

            return $this->sendError('Invalid server flag', [], 400);

        } catch (\Throwable $e) {
            return $this->sendError('Plant not found', [$e->getMessage()], 400);
        }
    }

    public function frontendByYear(Request $request)
    {
        $request->validate([
            'startTime' => 'required',
            'plantId'   => 'required|integer',
            'atun'      => 'required|string',
            'atpd'      => 'required|string',
        ]);

        $client = Client::where('username', $request->atun)
            ->where('password', $request->atpd)
            ->first();

        if (!$client) {
            return $this->sendError('Client not found', [], 400);
        }

        $plant = PlantInfo::where('user_id', $client->id)
            ->where('plant_no', $request->plantId)
            ->first();

        if (!$plant || empty($plant->atun) || empty($plant->atpd)) {
            return $this->sendError('Plant credentials not found for this user', [], 400);
        }

        try {
            if ($client->server_flag == 0) {
                $response = Http::withOptions([
                    'verify' => false,
                ])
                ->timeout(20)
                ->get(
                    'https://www.aotaisolarcloud.com/ATSolarInfo/appcanPlantStatisticsByYear.action',
                    [
                        'startTime' => $request->startTime,
                        'plantId'   => $request->plantId,
                        'atun'      => $request->atun,
                        'atpd'      => $request->atpd,
                    ]
                );

                if (!$response->successful()) {
                    return $this->sendError('Aotai API failed', [], 400);
                }

                return $this->sendResponse([
                    'byyear' => $response->json(),
                ], 'Plant fetched successfully');
            }

            if ($client->server_flag == 1) {
                $year = (int) $request->startTime;

                $monthlyRecords = TelemetryDailyTkwh::where('plant_id', $plant->id)
                    ->whereYear('record_date', $year)
                    ->selectRaw('MONTH(record_date) as month, SUM(tkwh) as total_tkwh')
                    ->groupBy('month')
                    ->orderBy('month')
                    ->get()
                    ->keyBy('month');

                $catisticsDataByYearList = [];
                for ($month = 1; $month <= 12; $month++) {
                    $catisticsDataByYearList[] = [
                        'power'      => (string) ($monthlyRecords[$month]->total_tkwh ?? '0.0'),
                        'recordTime' => (string) $month,
                    ];
                }

                return $this->sendResponse([
                    'byyear' => [
                        'catisticsDataByYearList' => $catisticsDataByYearList,
                    ],
                ], 'Plant fetched successfully');
            }

            return $this->sendError('Invalid server flag', [], 400);

        } catch (\Throwable $e) {
            return $this->sendError('Plant not found', [$e->getMessage()], 400);
        }
    }

    public function frontendByTotal(Request $request)
    {
        $request->validate([
            'startTime' => 'required',
            'plantId'   => 'required|integer',
            'atun'      => 'required|string',
            'atpd'      => 'required|string',
        ]);

        $client = Client::where('username', $request->atun)
            ->where('password', $request->atpd)
            ->first();

        if (!$client) {
            return $this->sendError('Client not found', [], 400);
        }

        $plant = PlantInfo::where('user_id', $client->id)
            ->where('plant_no', $request->plantId)
            ->first();

        if (!$plant || empty($plant->atun) || empty($plant->atpd)) {
            return $this->sendError('Plant credentials not found for this user', [], 400);
        }

        try {
            if ($client->server_flag == 0) {
                $response = Http::withOptions([
                    'verify' => false,
                ])
                ->timeout(20)
                ->get(
                    'https://www.aotaisolarcloud.com/ATSolarInfo/requestPlantEnergyList.action',
                    [
                        'plantId'   => $request->plantId,
                        'atun'      => $request->atun,
                        'atpd'      => $request->atpd,
                    ]
                );

                if (!$response->successful()) {
                    return $this->sendError('Aotai API failed', [], 400);
                }

                return $this->sendResponse([
                    'bytotal' => $response->json(),
                ], 'Plant fetched successfully');
            }

            if ($client->server_flag == 1) {
                $yearlyRecords = TelemetryDailyTkwh::where('plant_id', $plant->id)
                    ->selectRaw('YEAR(record_date) as year, SUM(tkwh) as total_tkwh')
                    ->groupBy('year')
                    ->orderBy('year')
                    ->get()
                    ->keyBy('year');

                $startYear = 2014;
                $currentYear = (int) date('Y');
                $plantEnergyList = [];

                for ($year = $startYear; $year <= $currentYear; $year++) {
                    $plantEnergyList[] = [
                        'power'      => (string) ($yearlyRecords[$year]->total_tkwh ?? '0.0'),
                        'recordTime' => (string) $year,
                    ];
                }

                return $this->sendResponse([
                    'bytotal' => [
                        'aotaipd'          => null,
                        'aotaiun'          => null,
                        'message'          => 'Get success',
                        'plantEnergyList'  => $plantEnergyList,
                        'rc'               => 0,
                        'yearCount'        => count($plantEnergyList),
                    ],
                ], 'Plant fetched successfully');
            }

            return $this->sendError('Invalid server flag', [], 400);

        } catch (\Throwable $e) {
            return $this->sendError('Plant not found', [$e->getMessage()], 400);
        }
    }

    public function createPlant(Request $request)
    {
        $query = [
            'userName'        => $request->userName,
            'password'        => $request->password,
            'plantName'       => $request->plantName,
            'city'            => $request->city,
            'longitude'       => $request->longitude,
            'latitude'        => $request->latitude,
            'stationtype'     => $request->stationtype ?? 0,
            'capacity'        => $request->capacity,
            'batterycapacity' => $request->batterycapacity,
        ];

        $response = Http::withOptions([
            'verify' => false,
        ])
        ->timeout(30)
        ->post(
            'https://www.aotaisolarcloud.com/ATSolarInfo/appcanxAddPlantToUser.action?' . http_build_query($query)
        );

        return response()->json([
            'status' => $response->status(),
            'data'   => $response->json(),
        ]);
    }

    public function addCollector(Request $request)
    {
        $query = [
            'userName' => $request->userName,
            'password' => $request->password,
            'plantId'  => $request->plantId,
            'Serial'   => $request->serial,
            'type'     => $request->type ?? 'WiFi-USB',
        ];

        $response = Http::withOptions([
            'verify' => false,
        ])
        ->timeout(30)
        ->post(
            'https://www.aotaisolarcloud.com/ATSolarInfo/appcanxAddCollectorToPlant.action?' . http_build_query($query)
        );

        return response()->json([
            'status' => $response->status(),
            'data'   => $response->json(),
        ]);
    }

}
