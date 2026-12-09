<?php

namespace App\Http\Controllers\API\V1;

use App\Models\User;
use App\Models\Client;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Http;
use App\Services\ShineMonitorService;

class AuthController extends BaseController
{
    /**
     * TP-Link (ShineMonitor) datalogger serial numbers.
     * Registration uses the ShineMonitor path (server_flag=2)
     * when wifi_serial_number matches one of these.
     */
    private const TP_LINK_SERIALS = [
        "I30000231157698389","E50000281677205404","E50000281673141082","E50000281701983044","E50000281694922971","E50000281682770925","E50000281701184823","E50000281686782559","E50000281674611196","E50000281682595400","E50000281690556457","E50000281711957784","E50000281716181815","E50000281711158981","E50000281682346609","E50000281700783142","E50000281714802493","E50000281697360228","E50000281714187895","E50000281674452363","E50000281686411955","E50000281695506690","E50000281712453857","E50000281684226012","E50000281691467689","E50000281701535774","E50000281700355874","E50000281686940509","E50000281675105842","E50000281797690745","E50000281712984982","E50000281694949159","E50000281712328219","E50000281695329897","E50000281693409090","E50000281699250487","E50000281694710502","E50000281678919506","E50000281708154907","E50000281712385694","E50000281691203138","E50000281689239316","E50000281702126043","E50000281714942503","E50000281714398562","E50000281682207076","E50000281717312222","E50000281700140824","E50000281694930033","E50000281710845348","E50000281719893071"
    ];

    public function generateCode()
    {
        $letters = [
            'A','B','C','D','E','F','G','H',
            'J','K','L','M','N','P','Q','R',
            'S','T','U','V','W','X','Y','Z'
        ];

        $result = [];

        // First fixed letter
        $result[] = 'A';

        // Random 6 letters
        for ($i = 0; $i < 6; $i++) {
            $result[] = $letters[array_rand($letters)];
        }

        // Last fixed letter
        $result[] = 'T';

        //return implode('', $result);

        return $this->sendResponse([
                'code' => implode('', $result),
            ], 'Company code successfully.');
    }

    public function companyRegister(Request $request): JsonResponse
    {
        try {
            // $signature = $request->header('X-Signature');  // Get header value

            // if (!$signature) {
            //     return $this->sendError('Missing signature header.', null, 400);
            // }
            $validated = $request->validate([
                'user_id'      => 'required|string|max:255',
                'company_name' => 'required|string|max:255',
                'email'        => 'required|email|max:255',
                'password'     => 'required|string',
                'c_password'   => 'required|same:password',
                'company_code' => 'required|string',
                'email_code'   => 'nullable|string|max:255',
            ]);

            // Single HTTP instance → Less CPU & Memory
            $http = Http::withOptions(['verify' => false]);

            /*
            |--------------------------------------------------------------------------
            | 1) SEND EMAIL CODE → ONLY IF email_code IS NOT SENT
            |--------------------------------------------------------------------------
            */
            if (empty($validated['email_code'])) {

                // External API call — streamed, no memory copy
                $res = $http->get(
                    'https://www.aotaisolarcloud.com/solarweb/auth/sendMailCodeWithCheck',
                    [
                        'email'    => $validated['email'],
                        'atun'     => '4gceshi',
                        'atpd'     => '123456',
                        'language' => 'en-us',
                    ]
                )->json();

                if (!isset($res['code'])) {
                    return $this->sendError('Invalid external response.', null, 500);
                }

                // Email already exists
                if ($res['code'] == -10) {
                    return $this->sendError(
                        'This email is already linked to an account.',
                        null,
                        400
                    );
                }

                // Now check company code only if email is valid
                if ($res['code'] == 0) {

                    $org = $http->get(
                        'https://www.aotaisolarcloud.com/ATSolarInfo/appcanxSearchOrganization.action',
                        ['organization' => $validated['company_code']]
                    )->json();

                    if (!isset($org['result'])) {
                        return $this->sendError('Invalid company API response.', null, 500);
                    }

                    if ($org['result']) {
                        return $this->sendError(
                            'Company code already exists.',
                            null,
                            400
                        );
                    }
                }

                return $this->sendResponse([], 'Verification code sent to email.');
            }

            /*
            |--------------------------------------------------------------------------
            | 2) REGISTER USER – ONLY after receiving email_code
            |--------------------------------------------------------------------------
            */
            $register = $http->get(
                'https://www.aotaisolarcloud.com/solarweb/user/register',
                [
                    'atun'      => $validated['user_id'],
                    'atpd'      => $validated['password'],
                    'code'      => $validated['company_code'],
                    'email'     => $validated['email'],
                    'checkcode' => $validated['email_code'],
                ]
            )->json();


            if (!isset($register['code'])) {
                return $this->sendError('Invalid registration response.', null, 500);
            }

            if ($register['code'] == -1) {
                return $this->sendError('Verification code error.', null, 400);
            }

            if ($register['code'] == -2) {
                return $this->sendError('Verification codes are inconsistent.', null, 400);
            }

            if ($register['code'] == -6) {
                return $this->sendError('Username overlap.', null, 400);
            }

            if ($register['code'] == 0) {

                // Webhook → lightweight POST (no headers needed)
                $webhookUrl = env('APP_URL') . "api/" . config('app.api_version') . "/webhook/company";

                $http->withHeaders([
                   'X-Signature' => "eyJhbGciOi3nMiGM6H9FNFUROf3wh7SmQ30",
                ])->post($webhookUrl, [
                    'atun'                => $validated['user_id'],
                    'atpd'                => $validated['password'],
                    'code'                => $validated['company_code'],
                    'email'               => $validated['email'],
                    'mobile_device_token' => '',
                    'company_name'        => $validated['company_name'],
                ]);

                return $this->sendResponse([], 'Company registered successfully.');
            }

            return $this->sendError('Registration failed.', [$register], 400);

        } catch (ValidationException $e) {
            return $this->sendError('Validation failed.', $e->errors(), 400);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'Failed to register user.');
        }
    }

    public function companyIndividual(Request $request): JsonResponse
    {
        try {
            //  $signature = $request->header('X-Signature');  // Get header value

            // if (!$signature) {
            //     return $this->sendError('Missing signature header.', null, 400);
            // }
            $validated = $request->validate([
                'user_id'                  => 'required|string|max:255',
                'password'                 => 'required|string',
                'c_password'               => 'required|same:password',
                'whatsapp_no'              => 'required',
                'home_name'                => 'required|string|max:255',
                'company_code'             => 'nullable|string',
                'wifi_serial_number'       => 'required|string|max:255',
                'inverter_serial_number'   => 'required|string|max:255',
                'city_name'                => 'required|string|max:255',
                'longitude'                => 'nullable|string',
                'latitude'                 => 'nullable|string',
                'time_zone'                => 'required|string|max:255',
                'station_type'             => 'required|string|max:255',
                'iserial'                  => 'nullable',
                'qq'                       => 'nullable',
                'email'                    => 'nullable|email',
                // 'azimuth'                  => 'nullable|string',
                // 'tilt'                     => 'nullable|string',
                // 'no_of_panel'              => 'nullable|integer',
                // 'panel_watt_peak'          => 'nullable|integer',
            ]);
            $dongle_no = null;

            // TP-Link (ShineMonitor): wifi_serial_number must exist in the static serial list
            $isTpLink = in_array($validated['wifi_serial_number'], self::TP_LINK_SERIALS, true);

            // TP-Link (ShineMonitor) registration
            if ($isTpLink) {
                $timezonesArr = [0 => 0, 1 => 3600, 2 => 7200, 3 => 10800, 4 => 14400, 5 => 18000, 55 => 19800, 6 => 21600, 7 => 25200, 8 => 28800, 9 => 32400, 10 => 36000, 11 => 39600, 12 => 43200, -1 => -3600, -2 => -7200, -3 => -10800, -4 => -14400,-5  => -18000,-6  => -21600, -7  => -25200, -8  => -28800, -9  => -32400, -10 => -36000, -11 => -39600, -12 => -43200];
                $validated['time_zone'] = $timezonesArr[$validated['time_zone']] ?? 0;

                if (\DB::table('clients')->where('username', $validated['user_id'])->exists()) {
                    return $this->sendError('Username already registered.', null, 400);
                }

                if (\DB::table('clients')->where('collector', $validated['wifi_serial_number'])->exists()) {
                    return $this->sendError('Collector already registered.', null, 400);
                }

                $shineResponse = app(ShineMonitorService::class)->registerOwner(
                    $validated['user_id'],
                    $validated['password'],
                    $validated['wifi_serial_number'],
                    $validated['whatsapp_no'],
                    $validated['email'] ?? null
                );

                if (!isset($shineResponse['err'])) {
                    return $this->sendError('Invalid external response.', null, 500);
                }

                if ($shineResponse['err'] != 0) {
                    return $this->sendError($this->shineMonitorError($shineResponse), null, 400);
                }

                $this->updateShinePlant($validated, $shineResponse);

                $dongle_no = $validated['wifi_serial_number'];
            }

            // Check if collector already exists when wifi_serial_number length >= 9
            if (!$isTpLink && strlen($validated['wifi_serial_number']) >= 10) {
                $dongle = \DB::table('dongles')
                    ->where('dongle_id', $validated['wifi_serial_number'])
                    ->first();
                if (!$dongle) {
                    return $this->sendError('Dongle not found.', null, 400);
                }
                $dongle_no = $validated['wifi_serial_number'];
                $validated['wifi_serial_number'] = $dongle->imei;

                $existing = \DB::table('clients')
                    ->where('collector', $validated['wifi_serial_number'])
                    ->first();

                if ($existing) {
                    return $this->sendError('Collector already registered.', null, 400);
                }
            }

            // Single HTTP instance → Less CPU & Memory
            $http = Http::withOptions(['verify' => false]);
            $server_flg = $isTpLink ? 2 : 1;
            if (!$isTpLink && strlen($validated['wifi_serial_number']) <= 10) {
                $server_flg = 0;
                $apiResponse = $http->asForm()->post('https://www.aotaisolarcloud.com/ATSolarInfo/userRegister.action', [
                    'userName'     => $validated['user_id'],
                    'password'     => $validated['password'],
                    'phone'        => $validated['whatsapp_no'],
                    'collector'    => $validated['wifi_serial_number'],
                    'plantName'    => $validated['home_name'],
                    'invertertype' => $validated['inverter_serial_number'],
                    'cityname'     => $validated['city_name'],
                    'longitude'    => $validated['longitude'],
                    'latitude'     => $validated['latitude'],
                    'gmt'          => $validated['time_zone'],
                    'plantType'    => $validated['station_type'],
                    'iSerial'      => '',
                    'QQ'           => '',
                    'email'        => '',
                    'parent'       => '',
                ]);

                $response = $apiResponse->json() ?? [];
                Log::info('External API response', ['body' => $apiResponse->body(), 'status' => $apiResponse->status()]);
                Log::channel('registration')->info('External API response', [
                    'body' => $apiResponse->body(),
                    'status' => $apiResponse->status(),
                    'username' => $validated['user_id']
                ]);

                $msg = $response['message'] ?? 'unknown';

                if ($msg == 'Users already exist') {
                    return $this->sendError('Users Or collector already exist.', null, 400);
                }

                if ($msg != 'success') {
                    return $this->sendError('Registration failed: ' . $msg, null, 400);
                }
            }

            $webhookUrl = rtrim(env('APP_URL'), '/') . "/api/" . config('app.api_version') . "/webhook/individual";

            $webhookPayload = [
                'server_flag'         => $server_flg,
                "userName"            => $validated['user_id'],
                "password"            => $validated['password'],
                "phone"               => $validated['whatsapp_no'],
                "collector"           => $validated['wifi_serial_number'],
                "dongle_no"           => $dongle_no,
                "plantName"           => $validated['home_name'],
                "invertertype"        => $validated['inverter_serial_number'],
                "cityname"            => $validated['city_name'],
                "longitude"           => $validated['longitude'],
                "latitude"            => $validated['latitude'],
                "gmt"                 => $validated['time_zone'],
                "plantType"           => $validated['station_type'],
                "mobile_device_token" => "",
                "company_code"        => $validated['company_code'],
                "iSerial"             => "",
                "QQ"                  => "",
                "email"               => $isTpLink ? ($validated['email'] ?? "") : "",
                "parent"              => "",
                // "azimuth"             => $validated['azimuth'] ?? null,
                // "tilt"                => $validated['tilt'] ?? null,
                // "no_of_panel"         => $validated['no_of_panel'] ?? null,
                // "panel_watt_peak"     => $validated['panel_watt_peak'] ?? null,
            ];

            Log::channel('webhook')->info('About to call webhook', [
                'url'     => $webhookUrl,
                'payload' => $webhookPayload,
            ]);

            try {
                $response = $http->timeout(30)->withHeaders([
                    'X-Signature'      => "eyJhbGciOi3nMiGM6H9FNFUROf3wh7SmQ30"
                ])->withBody(json_encode($webhookPayload), 'application/json')->post($webhookUrl);

                Log::channel('webhook')->info('Webhook response received', [
                    'username' => $validated['user_id'],
                    'status' => $response->status(),
                    'body'   => $response->body()
                ]);
            } catch (\Throwable $e) {
                Log::error('Webhook call failed', [
                    'error' => $e->getMessage(),
                    'url'   => $webhookUrl
                ]);
                Log::channel('registration')->error('Webhook call failed', [
                    'error' => $e->getMessage(),
                    'url' => $webhookUrl,
                    'username' => $validated['user_id']
                ]);
                Log::channel('webhook')->error('Webhook call failed', [
                    'error'    => $e->getMessage(),
                    'url'      => $webhookUrl,
                    'username' => $validated['user_id']
                ]);
            }

            Log::channel('registration')->info('Registration successful', [
                'username' => $validated['user_id'],
                'server_flg' => $server_flg
            ]);
            Log::channel('webhook')->info('Registration flow finished', [
                'username'   => $validated['user_id'],
                'server_flg' => $server_flg
            ]);

            return $this->sendResponse(['server_flg' => $server_flg], 'Individual registered successfully.');

        } catch (ValidationException $e) {
            return $this->sendError('Validation failed.', $e->errors(), 400);
        } catch (\Throwable $e) {
            $errorData = [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
                'request' => $request->all(),
                'timestamp' => now()->toDateTimeString(),
            ];

            Log::channel('registration')->error('Registration error', $errorData);
            Log::error('Registration error: ' . $e->getMessage());

            return $this->sendError('Failed to register user: ' . $e->getMessage(), null, 500);
        }
    }

    /**
     * After TP-Link registration, update the auto-created default plant
     * on ShineMonitor with the registration form fields (editPlant).
     * Failures are logged but never block registration.
     */
    private function updateShinePlant(array $validated, array $shine): void
    {
        try {
            $shineService = app(ShineMonitorService::class);

            $token  = $shine['dat']['token'] ?? null;
            $secret = $shine['dat']['secret'] ?? null;

            if (!$token || !$secret) {
                $auth = $shineService->auth($validated['user_id'], $validated['password']);
                if (($auth['err'] ?? -1) !== 0) {
                    return;
                }
                $token  = $auth['dat']['token'] ?? null;
                $secret = $auth['dat']['secret'] ?? null;
            }

            if (!$token || !$secret) {
                return;
            }

            $plants = $shineService->call('queryPlants', ['pagesize' => 50], $token, $secret);
            $pid = $plants['dat']['plant'][0]['pid'] ?? null;

            if (!$pid) {
                Log::channel('registration')->warning('ShineMonitor editPlant skipped: no plant found', [
                    'usr'      => $validated['user_id'],
                    'response' => $plants,
                ]);
                return;
            }

            $edit = $shineService->call('editPlant', [
                'plantid'          => $pid,
                'name'             => $validated['home_name'],
                'address.city'     => $validated['city_name'],
                'address.lon'      => $validated['longitude'] ?? null,
                'address.lat'      => $validated['latitude'] ?? null,
                'address.timezone' => $validated['time_zone'],
            ], $token, $secret);

            Log::channel('registration')->info('ShineMonitor editPlant response', [
                'usr'      => $validated['user_id'],
                'pid'      => $pid,
                'response' => $edit,
            ]);
        } catch (\Throwable $e) {
            Log::channel('registration')->error('ShineMonitor editPlant failed: ' . $e->getMessage(), [
                'usr' => $validated['user_id'],
            ]);
        }
    }

    private function shineMonitorError(array $res): string
    {
        $map = [
            6   => 'Parameter error.',
            7   => 'Missing required parameter.',
            15  => 'Invalid company key.',
            16  => 'Password verification failed.',
            19  => 'Mobile number format error.',
            20  => 'Email format error.',
            21  => 'Username format error.',
            259 => 'Invalid datalogger number.',
            519 => 'Username already exists.',
            520 => 'Datalogger already registered.',
        ];

        return $map[$res['err']] ?? ('Registration failed: ' . ($res['desc'] ?? 'unknown error'));
    }

    // public function companyRegister(Request $request): JsonResponse
    // {
    //     try {
    //          $validated = $request->validate([
    //             'user_id'      => 'required|string|max:255',
    //             'company_name' => 'required|string|max:255',
    //             'email'    => 'required|email|max:255|unique:clients,email',
    //             'password' => 'required',
    //             'c_password' => 'required|same:password',
    //             'company_code' => 'required',
    //             'email_code'    => 'nullable|string|max:255',
    //         ]);


    //         if(!$validated['email_code']){
    //             $companyResponse = Http::withOptions([
    //                 'verify' => false,   // Disable SSL verification
    //             ])->get('https://www.aotaisolarcloud.com/solarweb/auth/sendMailCodeWithCheck', [
    //                 'email' => $validated['email'],
    //                 'atun' => '4gceshi',
    //                 'atpd' => '123456',
    //                 'language' => 'en-us',
    //             ]);

    //             $company_data = json_decode($companyResponse->body(), true);

    //             if($company_data['code']==-10){
    //                 return $this->sendError('This email address is already linked to an account.', 'This email address is already linked to an account.', 400);
    //             }

    //             if($company_data['code']==0){
    //                 $responses = Http::withOptions([
    //                     'verify' => false, // if you need SSL verification disabled
    //                 ])->get('https://www.aotaisolarcloud.com/ATSolarInfo/appcanxSearchOrganization.action', [
    //                     'organization' => $validated['company_code'],
    //                 ]);

    //                 $company_code_data = json_decode($responses->body(), true);

    //                 if($company_code_data['result']==true){
    //                     return $this->sendError('This email address is already linked to an account.', 'This email address is already linked to an account.', 400);
    //                 }
    //             }
    //         }

    //         if($validated['email_code']){
    //             $registerResponse = Http::withOptions([
    //                 'verify' => false, // Disable SSL verification (use only if needed)
    //             ])->get('https://www.aotaisolarcloud.com/solarweb/user/register', [
    //                 'atun'      =>  $validated['user_id'],
    //                 'atpd'      =>  $validated['password'],
    //                 'code'      => $validated['company_code'],
    //                 'email'     => $validated['email'],
    //                 'checkcode' => $validated['email_code'],
    //             ]);
    //             $data = json_decode($registerResponse->body(), true);

    //             if($data['code']==-1){
    //                 return $this->sendError('Verification code error',$registerResponse->body(), 400);
    //             }

    //             if($data['code']==0){
    //                 $url = env('APP_URL')."api/".config('app.api_version')."/webhook/company";
    //                 $response = Http::withOptions([
    //                     'verify' => false, // optional, only if SSL issues
    //                 ])->post($url, [
    //                     'atun' => $validated['user_id'],
    //                     'atpd' => $validated['password'],
    //                     'code' => $validated['company_code'],
    //                     'email' => $validated['email'],
    //                     'mobile_device_token' => '',
    //                     'company_name' => $validated['company_name'],
    //                 ]);

    //                 return $this->sendResponse([], 'Company registered successfully.');
    //             }
    //         }
    //     } catch (ValidationException $e) {
    //         return $this->sendError('Validation failed', $e->errors(), 400);
    //     } catch (\Throwable $e) {
    //         return $this->handleException($e, 'Failed to register user');
    //     }
    // }
    public function register(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'name'     => 'required|string|max:255',
                'email'    => 'required|email|max:255|unique:users,email',
                'password' => 'required',
                'c_password' => 'required|same:password',
            ]);

            $user = User::create([
                'name'     => $validated['name'],
                'email'    => $validated['email'],
                'password' => Hash::make($validated['password']),
            ]);

            $token = $user->createToken('auth_token')->plainTextToken;

            return $this->sendResponse([
                'access_token' => $token,
                'token_type'   => 'Bearer',
                'user'         => $user,
            ], 'User registered successfully.');
        } catch (ValidationException $e) {
            return $this->sendError('Validation failed', $e->errors(), 400);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'Failed to register user');
        }
    }

    public function login(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'email'    => 'required|email',
                'password' => 'required|string',
            ]);

            if (!Auth::attempt($validated)) {
                return $this->sendError('Invalid credentials', [], 401);
            }

            $user = Auth::user();
            $success['access_token'] =  $user->createToken('auth_token')->plainTextToken;
            $success['name'] =  $user->name;
            $success['user'] = $user;
            $success['token_type'] = 'Bearer';

            return $this->sendResponse($success, 'User login successfully.');

        } catch (ValidationException $e) {
            return $this->sendError('Validation failed', $e->errors(), 400);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'Failed to login');
        }
    }

    public function logout(Request $request): JsonResponse
    {
        try {
            $request->user()->currentAccessToken()->delete();
            return $this->sendResponse([], 'Logged out successfully.');
        } catch (\Throwable $e) {
            return $this->handleException($e, 'Logout failed');
        }
    }

    public function profile(Request $request): JsonResponse
    {
        try {
            return $this->sendResponse($request->user(), 'User profile fetched successfully.');
        } catch (\Throwable $e) {
            return $this->handleException($e, 'Failed to fetch profile');
        }
    }

    public function index(Request $request)
    {
        try {
            $validated = $request->validate([
                'page'     => 'integer|min:1',
                'per_page' => 'integer|min:10|max:500',
                'search'   => 'nullable|string|max:100',
                'sort'     => 'nullable|in:id,name,email,created_at',
                'dir'      => 'nullable|in:asc,desc',
            ]);

            $perPage = $validated['per_page'] ?? 1;
            $sort    = $validated['sort'] ?? 'id';
            $dir     = $validated['dir'] ?? 'desc';
            $search  = $validated['search'] ?? null;

            $query = User::select('id', 'name', 'email', 'created_at')
                ->when($search, function ($q) use ($search) {
                    // ✅ Use full-text or LIKE search depending on index
                    $q->where(function ($sub) use ($search) {
                        $sub->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
                })
                ->orderBy($sort, $dir);

            // ✅ Use cursor pagination for large data
            $users = $query->cursorPaginate($perPage);

            return response()->json([
                'success'      => true,
                'message'      => 'Users fetched successfully',
                'per_page'     => $users->perPage(),
                'next_cursor'  => $users->nextCursor()?->encode(),
                'prev_cursor'  => $users->previousCursor()?->encode(),
                'data'         => $users->items(),
            ], 200);

        } catch (Exception $e) {
            Log::error('User List Error', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Internal server error.',
            ], 500);
        } finally {
            gc_collect_cycles(); // memory cleanup
        }
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'contact' => 'required|string|max:255',
            ]);

            $contact = $validated['contact'];
            $http = Http::withOptions(['verify' => false]);

            // Auto-detect if contact is email or mobile
            $isEmail = filter_var($contact, FILTER_VALIDATE_EMAIL);

            // Check if contact exists in clients table
            $clientExists = Client::where('username', $contact)->first();

            if (!$clientExists) {
                return $this->sendError('This contact is not registered in our system.', null, 404);
            }

            if($clientExists->server_flag == 0) {
                return $this->sendError('This contact is registered in our system but not available for password reset.', null, 404);
            }
            
            if ($isEmail) {
                // Send verification code to email
                $response = $http->get(
                    'https://www.aotaisolarcloud.com/solarweb/auth/sendMailCode',
                    [
                        'email'    => $contact,
                        'language' => 'en-us',
                        'atun'     => $clientExists->username,
                        'atpd'     => $clientExists->password,
                    ]
                );
            } 
            if (!$isEmail) {
                // Send verification code to mobile via SMS
                $otp = rand(100000, 999999);
                $message = "Use OTP {$otp} to verify your mobile. Do not share this code with anyone. — Heaven Customer App HEAVEN SOFTTECH PRIVATE LIMITED";
                
                $smsResponse = $http->get(
                    'http://dnd.saakshisoftware.in/api/mt/SendSMS',
                    [
                        'user'         => 'HEAVENDESIGNS',
                        'password'     => 'Heav@1234',
                        'senderid'     => 'HEVNSO',
                        'channel'      => 'trans',
                        'DCS'          => '0',
                        'flashsms'     => '0',
                        'number'       => '91' . ltrim($contact, '0'),
                        'text'         => $message,
                        'route'        => '15',
                        'DLTTemplateId'=> '1707177666839743183',
                        'PEID'         => '1701177614672995223',
                    ]
                );

                $smsResult = $smsResponse->json();

                // Store OTP in session or database for verification (optional)
                // For now, we'll just log it
                Log::info('SMS OTP sent', [
                    'mobile' => $contact,
                    'otp' => $otp,
                    'response' => $smsResult
                ]);

                $response = $smsResponse;
            }

            $result = $response->json();

            if ($isEmail) {
                // Handle email API response
                if (!isset($result['code'])) {
                    return $this->sendError('Invalid external response.', null, 500);
                }

                if ($result['code'] == -10) {
                    return $this->sendError('This contact is already linked to an account.', null, 400);
                }

                if ($result['code'] == 0) {
                    return $this->sendResponse([], 'Verification code sent to email successfully.');
                }

                return $this->sendError('Failed to send verification code.', $result, 400);
            } else {
                // Handle SMS API response
                if (isset($smsResult['ErrorCode']) && $smsResult['ErrorCode'] == '000') {
                    return $this->sendResponse([], 'Verification code sent to mobile successfully.');
                }

                return $this->sendError('Failed to send SMS verification code.', $smsResult, 400);
            }

        } catch (ValidationException $e) {
            return $this->sendError('Validation failed.', $e->errors(), 400);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'Failed to send forgot password verification.');
        }
    }

    public function changePassword(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'userName'    => 'required|string|max:255',
                'password'    => 'required|string',
                'newPassword' => 'required|string',
                'server_flag' => 'required|integer|in:0,1,2',
            ]);

            $http = Http::withOptions(['verify' => false]);

            if($validated['server_flag']==0){
                $response = $http->asForm()->post(
                    'https://www.aotaisolarcloud.com/ATSolarInfo/changePassword.action',
                    [
                        'userName'    => $validated['userName'],
                        'password'    => $validated['password'],
                        'newPassword' => $validated['newPassword'],
                    ]
                );

                $result = $response->json();
                if (!isset($result['message'])) {
                    return $this->sendError('Invalid external response.', null, 500);
                }
            }
            
            Client::where('username', $validated['userName'])->update(['password' => $validated['newPassword']]);
            \DB::table('inverters')->where('atun', $validated['userName'])->update(['atpd' => $validated['newPassword']]);
            \DB::table('inverter_details')->where('atun', $validated['userName'])->update(['atpd' => $validated['newPassword']]);
            \DB::table('inverter_faults')->where('atun', $validated['userName'])->update(['atpd' => $validated['newPassword']]);
            \DB::table('inverter_status')->where('atun', $validated['userName'])->update(['atpd' => $validated['newPassword']]);
            \DB::table('plant_infos')->where('atun', $validated['userName'])->update(['atpd' => $validated['newPassword']]);
            \DB::table('solar_power_logs')->where('atun', $validated['userName'])->update(['atpd' => $validated['newPassword']]);
            \DB::table('telemetry_daily_tkwh')->where('atun', $validated['userName'])->update(['atpd' => $validated['newPassword']]);
            \DB::table('telemetry_pow')->where('atun', $validated['userName'])->update(['atpd' => $validated['newPassword']]);

            return $this->sendResponse([], 'Password changed successfully.');

            // if ($result['message'] == 'success') {
            //     // Update server_flag in clients table if needed
            //     if ($validated['server_flag'] == 1) {
            //         Client::where('username', $validated['userName'])->update(['server_flag' => 1]);
            //     }

            //     return $this->sendResponse([], 'Password changed successfully.');
            // }

            // return $this->sendError('Failed to change password.', $result, 400);

        } catch (ValidationException $e) {
            return $this->sendError('Validation failed.', $e->errors(), 400);
        } catch (\Throwable $e) {
            return $this->handleException($e, 'Failed to change password.');
        }
    }

    // public function index(Request $request)
    // {
    //     $perPage = $request->input('per_page', 1);
    //     $lastId = $request->input('last_id', null);

    //     $query = User::select('id', 'name', 'email', 'created_at')
    //         ->orderBy('id', 'asc');

    //     if ($lastId) {
    //         $query->where('id', '>', $lastId);
    //     }

    //     $users = $query->limit($perPage)->get();

    //     return response()->json([
    //         'success' => true,
    //         'message' => 'Batch fetched successfully',
    //         'last_id' => $users->last()?->id,
    //         'has_more' => $users->count() === $perPage,
    //         'data' => $users,
    //     ], 200);
    // }
}
