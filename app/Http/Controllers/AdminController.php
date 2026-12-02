<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Product;
use App\Models\Order;
use App\Models\PaymentLog;
use App\Models\Setting;
use App\Models\User;
use App\Models\AccountStock;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class AdminController extends Controller
{
    /**
     * Display admin dashboard with stats and charts.
     */
    public function dashboard()
    {
        $user = auth()->user();
        $isAdmin = $user->role === 'admin';

        // Helper to query orders belonging to the user
        $orderQuery = function () use ($user) {
            return Order::whereHas('product', function ($pq) use ($user) {
                $pq->where('user_id', $user->id);
            });
        };

        // Helper to query products belonging to the user
        $productQuery = function () use ($user) {
            return Product::where('user_id', $user->id);
        };

        // 1. Wallets & Earnings (Akurasi Omzet, Modal H2H, dan Laba Bersih)
        $allSuccessOrders = $orderQuery()
            ->select(['id', 'product_id', 'total_amount', 'cost_price', 'profit', 'escrow_status', 'payment_method', 'created_at'])
            ->whereIn('status', ['success', 'paid', 'proses', 'sukses'])
            ->with('product:id,harga_modal')
            ->get();

        $totalRevenue = 0;
        $totalCost = 0;
        $releasedProfit = 0;

        $todayStr = Carbon::now()->format('Y-m-d');
        $monthPrefix = Carbon::now()->format('Y-m');

        $todayRevenue = 0;
        $todayCost = 0;
        $todayProfit = 0;
        $todaySalesCount = 0;

        $monthRevenue = 0;
        $monthCost = 0;
        $monthProfit = 0;
        $monthSalesCount = 0;

        $qrisRevenue = 0;
        $qrisProfit = 0;
        $qrisCount = 0;

        $balanceRevenue = 0;
        $balanceProfit = 0;
        $balanceCount = 0;

        $dailyRevenueMap = [];
        $dailyProfitMap = [];

        foreach ($allSuccessOrders as $order) {
            $rev = (int) $order->total_amount;
            $cost = $order->getEffectiveCostPrice();
            $prof = $order->getEffectiveProfit();

            $totalRevenue += $rev;
            $totalCost += $cost;

            if (in_array($order->escrow_status, ['released', 'none', null, ''], true)) {
                $releasedProfit += $prof;
            }

            $orderDateStr = $order->created_at ? $order->created_at->format('Y-m-d') : '';
            if ($orderDateStr !== '') {
                $dailyRevenueMap[$orderDateStr] = ($dailyRevenueMap[$orderDateStr] ?? 0) + $rev;
                $dailyProfitMap[$orderDateStr] = ($dailyProfitMap[$orderDateStr] ?? 0) + $prof;
            }

            if ($orderDateStr === $todayStr) {
                $todayRevenue += $rev;
                $todayCost += $cost;
                $todayProfit += $prof;
                $todaySalesCount++;
            }

            if ($orderDateStr !== '' && str_starts_with($orderDateStr, $monthPrefix)) {
                $monthRevenue += $rev;
                $monthCost += $cost;
                $monthProfit += $prof;
                $monthSalesCount++;
            }

            if ($order->payment_method === 'balance') {
                $balanceRevenue += $rev;
                $balanceProfit += $prof;
                $balanceCount++;
            } else {
                $qrisRevenue += $rev;
                $qrisProfit += $prof;
                $qrisCount++;
            }
        }

        // Tambah komisi/cashback lama (jika ada)
        $totalCommissions = (int) Order::where('user_id', $user->id)
            ->whereIn('status', ['success', 'paid', 'proses', 'sukses'])
            ->sum('commission_earned');

        $totalNetProfit = ($totalRevenue - $totalCost) + $totalCommissions;

        // Deduct seller transfers to their user balance
        $totalTransferred = (int) \App\Models\BalanceTransaction::where('user_id', $user->id)
            ->where('type', 'transfer_in')
            ->where('status', 'success')
            ->where('description', 'like', '%Transfer dari Dompet Seller%')
            ->sum('amount');

        $walletBalance = $releasedProfit + $totalCommissions - $totalTransferred;

        // Saldo Tertahan (Held or Disputed)
        $heldBalance = $orderQuery()
            ->whereIn('escrow_status', ['held', 'disputed'])
            ->sum('escrow_amount');

        // Saldo Orderkuota (Admin only)
        $orderkuotaBalance = 0;
        if ($isAdmin) {
            $orderkuotaBalance = app(\App\Services\OrderkuotaService::class)->getSaldoOrderkuota();
        }

        $totalSalesCount = $allSuccessOrders->count();
        $totalOrdersCount = $orderQuery()->count();

        $readyStockCount = 0;
        $userProducts = $productQuery()
            ->select(['id', 'stock'])
            ->withCount(['stocks as ready_stocks_count' => fn ($q) => $q->where('status', 'ready')])
            ->get();
        foreach ($userProducts as $p) {
            $readyStockCount += $p->stock;
        }

        // 2. Trend Pendapatan & Keuntungan Harian (Last 7 Days)
        $chartLabels = [];
        $chartData = [];
        $chartProfitData = [];
        for ($i = 6; $i >= 0; $i--) {
            $date = Carbon::now()->subDays($i);
            $dateKey = $date->format('Y-m-d');
            $chartLabels[] = $date->isoFormat('D MMM');
            $chartData[] = $dailyRevenueMap[$dateKey] ?? 0;
            $chartProfitData[] = $dailyProfitMap[$dateKey] ?? 0;
        }

        // 3. Rasio Status Order (Donut Chart)
        $statusSuccess = $totalSalesCount;
        $statusPending = $orderQuery()->whereIn('status', ['pending', 'pending_manual'])->count();
        $statusExpired = $orderQuery()->where('status', 'expired')->count();

        $donutLabels = ['Sukses', 'Pending', 'Expired'];
        $donutData = [$statusSuccess, $statusPending, $statusExpired];

        return view('admin.dashboard', compact(
            'totalRevenue',
            'totalCost',
            'totalNetProfit',
            'totalTransferred',
            'walletBalance',
            'heldBalance',
            'orderkuotaBalance',
            'totalSalesCount',
            'totalOrdersCount',
            'readyStockCount',
            'todayRevenue',
            'todayCost',
            'todayProfit',
            'todaySalesCount',
            'monthRevenue',
            'monthCost',
            'monthProfit',
            'monthSalesCount',
            'qrisRevenue',
            'qrisProfit',
            'qrisCount',
            'balanceRevenue',
            'balanceProfit',
            'balanceCount',
            'chartLabels',
            'chartData',
            'chartProfitData',
            'donutLabels',
            'donutData'
        ));
    }

    /**
     * Get real-time Orderkuota balance.
     */
    public function orderkuotaBalance()
    {
        if (auth()->user()->role !== 'admin') {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $balance = app(\App\Services\OrderkuotaService::class)->getSaldoOrderkuota(true);

        return response()->json([
            'success' => is_numeric($balance),
            'balance' => $balance,
            'formatted_balance' => is_numeric($balance) ? 'Rp ' . number_format($balance, 0, ',', '.') : $balance
        ]);
    }

    /**
     * Transfer seller wallet balance to user account balance.
     */
    public function transferToBalance(Request $request)
    {
        $request->validate([
            'amount' => 'required|integer|min:1000',
        ]);

        $user = auth()->user();
        $amount = (int) $request->amount;

        try {
            DB::transaction(function () use ($user, $amount) {
                // Lock the user balance row
                $balanceRecord = \App\Models\UserBalance::where('user_id', $user->id)->lockForUpdate()->first();
                if (!$balanceRecord) {
                    $balanceRecord = $user->getOrCreateBalance();
                    $balanceRecord = \App\Models\UserBalance::where('user_id', $user->id)->lockForUpdate()->first();
                }

                // Calculate current seller wallet balance
                $orderQuery = Order::whereHas('product', function ($pq) use ($user) {
                    $pq->where('user_id', $user->id);
                });

                $walletBalance = 0;
                
                // Profit dari penjualan produk sendiri yang sudah dirilis atau non-escrow
                $successfulOrders = $orderQuery
                    ->whereIn('status', ['success', 'paid', 'proses', 'sukses'])
                    ->whereIn('escrow_status', ['released', 'none'])
                    ->with('product')
                    ->get();
                foreach ($successfulOrders as $order) {
                    $walletBalance += $order->getEffectiveProfit();
                }

                // Tambah komisi/cashback yang didapatkan dari pembelian produk
                $totalCommissions = Order::where('user_id', $user->id)
                    ->whereIn('status', ['success', 'paid', 'proses', 'sukses'])
                    ->sum('commission_earned');
                $walletBalance += $totalCommissions;

                // Deduct already transferred amounts
                $totalTransferred = \App\Models\BalanceTransaction::where('user_id', $user->id)
                    ->where('type', 'transfer_in')
                    ->where('status', 'success')
                    ->where('description', 'like', '%Transfer dari Dompet Seller%')
                    ->sum('amount');

                $availableBalance = $walletBalance - $totalTransferred;

                if ($amount > $availableBalance) {
                    throw new \Exception('Saldo dompet seller tidak mencukupi untuk transfer nominal tersebut. Maksimal transfer: Rp ' . number_format($availableBalance, 0, ',', '.'));
                }

                $balanceBefore = $balanceRecord->balance;
                $balanceRecord->increment('balance', $amount);
                $balanceRecord->refresh();

                \App\Models\BalanceTransaction::create([
                    'user_id' => $user->id,
                    'type' => 'transfer_in',
                    'amount' => $amount,
                    'balance_before' => $balanceBefore,
                    'balance_after' => $balanceRecord->balance,
                    'description' => 'Transfer dari Dompet Seller',
                    'status' => 'success',
                ]);
            });
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Berhasil memindahkan saldo Rp ' . number_format($amount, 0, ',', '.') . ' ke saldo akun Anda.');
    }

    /**
     * Display products page (CRUD).
     */
    public function products(Request $request)
    {
        $user = auth()->user();
        $categories = \App\Models\Category::withCount(['products'])->orderBy('sort_order', 'asc')->orderBy('name', 'asc')->get();
        $vpsServers = \App\Models\VpsServer::orderBy('name', 'asc')->get();

        $selectedCategory = null;
        if ($request->filled('category_id')) {
            if ($request->category_id === 'uncategorized') {
                $uncatCount = Product::whereNull('category_id')
                    ->when($user->role !== 'admin', fn($q) => $q->where('user_id', $user->id))
                    ->count();
                $selectedCategory = (object) [
                    'id' => 'uncategorized',
                    'name' => 'Tanpa Kategori',
                    'type' => 'general',
                    'type_label' => 'Produk Tanpa Kategori',
                    'type_badge' => 'Umum',
                    'image_path' => null,
                    'products_count' => $uncatCount,
                ];
            } else {
                $selectedCategory = $categories->firstWhere('id', (int) $request->category_id);
            }
        }

        if ($user->role !== 'admin') {
            $sellers = collect();
        } else {
            $sellers = User::whereIn('role', ['seller', 'admin'])->where('is_verified', true)->orderBy('name', 'asc')->get();
        }

        $products = collect();
        if ($selectedCategory) {
            $query = Product::with(['seller', 'category', 'vpsServer'])
                ->withCount(['stocks as ready_stocks_count' => fn ($q) => $q->where('status', 'ready')]);

            if ($user->role !== 'admin') {
                $query->where('user_id', $user->id);
            }

            if ($selectedCategory->id === 'uncategorized') {
                $query->whereNull('category_id');
            } else {
                $query->where('category_id', $selectedCategory->id);
            }

            $products = $query->orderBy('created_at', 'desc')->get();
        }

        // Hitung produk tanpa kategori untuk ditampilkan di card view awal jika ada
        $uncategorizedCount = Product::whereNull('category_id')
            ->when($user->role !== 'admin', fn($q) => $q->where('user_id', $user->id))
            ->count();

        return view('admin.products', compact('products', 'sellers', 'categories', 'vpsServers', 'selectedCategory', 'uncategorizedCount'));
    }

    /**
     * AJAX Lookup single product code from OKEConnect.
     */
    public function lookupOkeconnectProduct(Request $request)
    {
        $code = (string) $request->query('code', '');
        $result = app(\App\Services\OrderkuotaService::class)->lookupProductByCode($code);

        return response()->json($result);
    }

    /**
     * Store new product.
     */
    public function storeProduct(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
            'category_id' => 'nullable|exists:categories,id',
            'vps_server_id' => 'nullable|exists:vps_servers,id',
            'vps_command_template' => 'nullable|string|max:1000',
            'description' => 'nullable|string',
            'price' => 'required|integer|min:0',
            'harga_modal' => 'nullable|integer|min:0',
            'duration_days' => auth()->user()->role === 'admin' ? 'required|integer|min:1' : 'nullable|integer|min:1',
            'config_template' => 'nullable|string',
            'stock' => 'nullable|integer|min:0',
            'accounts_input' => 'nullable|string',
            'orderkuota_product_code' => 'nullable|string|max:50',
            'success_instruction' => 'nullable|string',
            'user_id' => 'nullable|exists:users,id',
            'visibility' => 'nullable|in:all,admin_seller,admin_only',
        ]);

        // Jika kode produk OKEConnect diisi, sinkronkan otomatis harga_modal & status dari OKEConnect
        $syncedFromOke = null;
        if ($request->filled('orderkuota_product_code') && !app()->runningUnitTests()) {
            $lookup = app(\App\Services\OrderkuotaService::class)->lookupProductByCode($request->orderkuota_product_code);
            if (!empty($lookup['success']) && !empty($lookup['price'])) {
                $syncedFromOke = $lookup;
            }
        }

        DB::transaction(function () use ($request, $syncedFromOke) {
            $data = $request->all();
            if (auth()->user()->role !== 'admin' || empty($data['user_id'])) {
                $data['user_id'] = auth()->id();
            }

            if ($syncedFromOke) {
                $data['harga_modal'] = (int) $syncedFromOke['price'];
                $data['status'] = $syncedFromOke['status'];
            }

            // Restrict VPS automation settings to admin users only
            if (auth()->user()->role !== 'admin') {
                $data['vps_server_id'] = null;
                $data['vps_command_template'] = null;
                $data['duration_days'] = $data['duration_days'] ?? 30; // Default for seller if hidden
            }

            // Handle image upload
            if ($request->hasFile('image')) {
                $data['image_path'] = $request->file('image')->store('products', 'public');
            }

            // Parse accounts input if present
            $accounts = [];
            if ($request->filled('accounts_input')) {
                $accounts = preg_split('/\r?\n\s*\r?\n/', $request->accounts_input);
                $accounts = array_filter(array_map('trim', $accounts));
                $data['stock'] = count($accounts);
            } else {
                $data['stock'] = $data['stock'] ?? 0;
            }

            $product = Product::create($data);

            // Create account stocks
            foreach ($accounts as $accountData) {
                AccountStock::create([
                    'product_id' => $product->id,
                    'account_data' => $accountData,
                    'status' => 'ready',
                ]);
            }
        });

        $msg = 'Produk berhasil ditambahkan.';
        if ($syncedFromOke) {
            $msg .= ' Harga modal otomatis disinkronkan dari OKEConnect (' . $syncedFromOke['formatted_price'] . ').';
        }

        return redirect()->route('admin.products')->with('success', $msg);
    }

    /**
     * Update existing product.
     */
    public function updateProduct(Request $request, $id)
    {
        $product = Product::findOrFail($id);

        // Authorization check
        if (auth()->user()->role !== 'admin' && $product->user_id !== auth()->id()) {
            return redirect()->route('admin.products')->with('error', 'Anda tidak memiliki akses untuk memperbarui produk ini.');
        }

        $request->validate([
            'name' => 'required|string|max:255',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
            'category_id' => 'nullable|exists:categories,id',
            'vps_server_id' => 'nullable|exists:vps_servers,id',
            'vps_command_template' => 'nullable|string|max:1000',
            'description' => 'nullable|string',
            'price' => 'required|integer|min:0',
            'harga_modal' => 'nullable|integer|min:0',
            'duration_days' => 'required|integer|min:1',
            'config_template' => 'nullable|string',
            'stock' => 'nullable|integer|min:0',
            'accounts_input' => 'nullable|string',
            'orderkuota_product_code' => 'nullable|string|max:50',
            'success_instruction' => 'nullable|string',
            'user_id' => 'nullable|exists:users,id',
            'visibility' => 'nullable|in:all,admin_seller,admin_only',
        ]);

        // Jika kode produk OKEConnect diisi, sinkronkan otomatis harga_modal & status dari OKEConnect
        $syncedFromOke = null;
        if ($request->filled('orderkuota_product_code') && !app()->runningUnitTests()) {
            $lookup = app(\App\Services\OrderkuotaService::class)->lookupProductByCode($request->orderkuota_product_code);
            if (!empty($lookup['success']) && !empty($lookup['price'])) {
                $syncedFromOke = $lookup;
            }
        }

        DB::transaction(function () use ($product, $request, $syncedFromOke) {
            $data = $request->all();
            if (auth()->user()->role !== 'admin') {
                unset($data['user_id']); // Seller cannot change the owner
                // Restrict VPS automation settings to admin users only (preserve existing config in DB by unsetting)
                unset($data['vps_server_id']);
                unset($data['vps_command_template']);
            }

            if ($syncedFromOke) {
                $data['harga_modal'] = (int) $syncedFromOke['price'];
                $data['status'] = $syncedFromOke['status'];
            }

            // Handle image upload
            if ($request->hasFile('image')) {
                if ($product->image_path) {
                    Storage::disk('public')->delete($product->image_path);
                }
                $data['image_path'] = $request->file('image')->store('products', 'public');
            }

            if ($request->has('accounts_input')) {
                $accounts = preg_split('/\r?\n\s*\r?\n/', $request->accounts_input);
                $accounts = array_filter(array_map('trim', $accounts));
                
                // Delete existing ready stocks
                $product->stocks()->where('status', 'ready')->delete();

                // Create new ready stocks
                foreach ($accounts as $accountData) {
                    AccountStock::create([
                        'product_id' => $product->id,
                        'account_data' => $accountData,
                        'status' => 'ready',
                    ]);
                }

                if (!empty($accounts)) {
                    $data['stock'] = count($accounts);
                } else {
                    $data['stock'] = $data['stock'] ?? 0;
                }
            } else {
                $data['stock'] = $data['stock'] ?? 0;
            }

            $product->update($data);

            // Backfill transaksi historis produk ini jika cost_price sebelumnya kosong/0
            $effectiveModal = (int) ($product->harga_modal ?? 0);
            if ($effectiveModal > 0) {
                $unfilledOrders = Order::where('product_id', $product->id)
                    ->where(function ($q) {
                        $q->whereNull('cost_price')->orWhere('cost_price', '<=', 0);
                    })
                    ->get();
                foreach ($unfilledOrders as $ord) {
                    $ord->update([
                        'cost_price' => $effectiveModal,
                        'profit' => (int) $ord->total_amount - $effectiveModal,
                    ]);
                }
            }
        });

        $msg = 'Produk berhasil diperbarui.';
        if ($syncedFromOke) {
            $msg .= ' Harga modal otomatis disinkronkan dari OKEConnect (' . $syncedFromOke['formatted_price'] . ').';
        }

        return redirect()->route('admin.products')->with('success', $msg);
    }

    /**
     * Delete product.
     */
    public function deleteProduct($id)
    {
        $product = Product::findOrFail($id);
        
        // Authorization check
        if (auth()->user()->role !== 'admin' && $product->user_id !== auth()->id()) {
            return redirect()->route('admin.products')->with('error', 'Anda tidak memiliki akses untuk menghapus produk ini.');
        }

        DB::transaction(function () use ($product) {
            $product->delete();
        });

        return redirect()->route('admin.products')->with('success', 'Produk berhasil dihapus.');
    }

    /**
     * View and filter orders and payment logs.
     */
    public function transactions(Request $request)
    {
        $status = $request->query('status');

        $query = Order::with('product.seller')
            ->where(function ($q) {
                $q->whereNull('payment_method')
                  ->orWhere('payment_method', '!=', 'topup_balance');
            })
            ->where('id', 'not like', 'TOP-%')
            ->orderBy('created_at', 'desc');

        // Filter by seller if not admin
        if (auth()->user()->role !== 'admin') {
            $query->whereHas('product', function ($q) {
                $q->where('user_id', auth()->id());
            });
        }

        if ($status) {
            if ($status === 'pending') {
                $query->whereIn('status', ['pending', 'pending_manual']);
            } elseif ($status === 'success') {
                $query->whereIn('status', ['success', 'paid', 'sukses']);
            } elseif ($status === 'failed' || $status === 'gagal') {
                $query->whereIn('status', ['failed', 'gagal']);
            } elseif ($status === 'rejected') {
                $query->whereIn('status', ['rejected', 'ditolak']);
            } else {
                $query->where('status', $status);
            }
        }

        $orders = $query->paginate(15)->withQueryString();

        // Separate Top Up Saldo history (Admin only)
        $topupOrders = collect();
        if (auth()->user()->role === 'admin') {
            $topupQuery = Order::where(function ($q) {
                    $q->where('payment_method', 'topup_balance')
                      ->orWhere('id', 'like', 'TOP-%');
                })
                ->orderBy('created_at', 'desc');

            if ($status) {
                if ($status === 'pending') {
                    $topupQuery->whereIn('status', ['pending', 'pending_manual']);
                } elseif ($status === 'success') {
                    $topupQuery->whereIn('status', ['success', 'paid', 'sukses']);
                } elseif ($status === 'failed' || $status === 'gagal') {
                    $topupQuery->whereIn('status', ['failed', 'gagal']);
                } elseif ($status === 'rejected') {
                    $topupQuery->whereIn('status', ['rejected', 'ditolak']);
                } else {
                    $topupQuery->where('status', $status);
                }
            }

            $topupOrders = $topupQuery->paginate(10, ['*'], 'topup_page')->withQueryString();
        }

        // Scoped payment logs matching the products/orders
        $paymentLogsQuery = PaymentLog::with('order.product')->orderBy('created_at', 'desc');
        if (auth()->user()->role !== 'admin') {
            $paymentLogsQuery->whereHas('order.product', function ($q) {
                $q->where('user_id', auth()->id());
            });
        }
        $paymentLogs = $paymentLogsQuery->limit(20)->get();

        return view('admin.transactions', compact('orders', 'topupOrders', 'paymentLogs', 'status'));
    }

    /**
     * Display configurations (QRIS & webhook secret).
     */
    public function settings()
    {
        $qrisStaticString = Setting::get('qris_static_string', '');
        $apiSecretKey = Setting::get('api_secret_key', '');
        return view('admin.settings', compact('qrisStaticString', 'apiSecretKey'));
    }

    /**
     * Update configurations.
     */
    public function updateSettings(Request $request)
    {
        $request->validate([
            'qris_static_string' => 'nullable|string',
            'api_secret_key' => 'nullable|string|min:8',
        ]);

        Setting::set('qris_static_string', $request->qris_static_string);
        Setting::set('api_secret_key', $request->api_secret_key);

        return redirect()->route('admin.settings')->with('success', 'Pengaturan berhasil diperbarui.');
    }

    /**
     * Display supplier settings page.
     */
    public function supplierSettings()
    {
        $memberId = Setting::get('orderkuota_member_id', '');
        $apiKey = Setting::get('orderkuota_api_key', '');
        $pin = Setting::get('orderkuota_pin', '');
        $mode = Setting::get('orderkuota_mode', 'sandbox');
        $priceListId = Setting::get('orderkuota_price_list_id', '905ccd028329b0a');
        $webhookSecret = Setting::get('orderkuota_webhook_secret', '');
        $callbackUrl = route('api.callback.okeconnect');

        return view('admin.supplier_settings', compact('memberId', 'apiKey', 'pin', 'mode', 'priceListId', 'webhookSecret', 'callbackUrl'));
    }

    /**
     * Update supplier settings.
     */
    public function updateSupplierSettings(Request $request)
    {
        $request->validate([
            'orderkuota_member_id' => 'nullable|string|max:255',
            'orderkuota_api_key' => 'nullable|string|max:255',
            'orderkuota_pin' => 'nullable|string|max:10',
            'orderkuota_mode' => 'required|in:sandbox,production',
            'orderkuota_price_list_id' => 'nullable|string|max:255',
            'orderkuota_webhook_secret' => 'nullable|string|max:255',
        ]);

        Setting::set('orderkuota_member_id', $request->orderkuota_member_id);
        Setting::set('orderkuota_api_key', $request->orderkuota_api_key);
        Setting::set('orderkuota_pin', $request->orderkuota_pin);
        Setting::set('orderkuota_mode', $request->orderkuota_mode);
        Setting::set('orderkuota_price_list_id', $request->orderkuota_price_list_id);
        Setting::set('orderkuota_webhook_secret', trim((string) $request->orderkuota_webhook_secret));

        return redirect()->route('admin.supplier_settings')->with('success', 'Pengaturan API Supplier berhasil diperbarui.');
    }

    /**
     * Manually mark an H2H/processing transaction as SUKSES (with optional SN).
     */
    public function markTransactionSuccess(Request $request, $id)
    {
        $order = Order::with('product')->findOrFail($id);
        if (in_array($order->status, ['gagal', 'failed']) && $order->refunded_at !== null) {
            return redirect()->back()->with('error', 'Pesanan ini sudah gagal dan saldonya telah di-refund ke pembeli.');
        }

        $sn = trim((string) $request->input('sn', ''));
        $updateData = [
            'status' => 'sukses',
            'fulfillment_stage' => 'done',
            'is_preorder' => false,
        ];
        if ($sn !== '') {
            $updateData['sn'] = $sn;
        }
        $order->update($updateData);

        if (!app()->runningUnitTests()) {
            try {
                app(\App\Services\WhatsappService::class)->sendAutomatedNotification(
                    'order_success',
                    \App\Services\WhatsappService::formatOrderSuccessMessage($order->fresh('product'), 'Konfirmasi Admin')
                );
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error("markTransactionSuccess WA error: " . $e->getMessage());
            }
        }

        return redirect()->back()->with('success', "Transaksi {$order->id} berhasil ditandai sebagai SUKSES.");
    }

    /**
     * Manually mark a failed supplier order as GAGAL and auto-refund buyer balance.
     */
    public function markTransactionFailedAndRefund(Request $request, $id)
    {
        $order = Order::with('product')->findOrFail($id);
        $reason = trim((string) $request->input('reason', 'Dinyatakan gagal di OKEConnect oleh Admin'));

        $didRefund = $order->refundToBuyer($reason, 'gagal');

        if ($didRefund) {
            return redirect()->back()->with('success', "Transaksi {$order->id} ditandai GAGAL dan dana Rp " . number_format($order->total_amount, 0, ',', '.') . " telah dikembalikan ke saldo akun pembeli.");
        }

        if ($order->user_id && $order->refunded_at !== null) {
            return redirect()->back()->with('success', "Transaksi {$order->id} ditandai GAGAL (refund sudah pernah tercatat sebelumnya).");
        }

        return redirect()->back()->with('success', "Transaksi {$order->id} ditandai GAGAL (pesanan guest tanpa akun — harap refund manual jika pembayaran sudah masuk).");
    }

    /**
     * Trigger manual Okeconnect product status synchronization.
     */
    public function syncOkeconnectProducts()
    {
        if (auth()->user()->role !== 'admin') {
            return redirect()->back()->with('error', 'Akses ditolak.');
        }

        $result = app(\App\Services\OrderkuotaService::class)->syncProductStatuses();

        if ($result['success']) {
            return redirect()->route('admin.products')->with('success', $result['message']);
        }

        return redirect()->route('admin.products')->with('error', $result['message']);
    }

    /**
     * Trigger manual check and send current product statuses to Admin via WhatsApp.
     */
    public function whatsappCheckStockAdmin()
    {
        if (auth()->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak.'
            ], 403);
        }

        // Jalankan sinkronisasi status terbaru terlebih dahulu (notifikasi perubahan otomatis tetap bekerja jika ada yg berubah)
        app(\App\Services\OrderkuotaService::class)->syncProductStatuses();

        // Kirim status terkini semua produk ke WA admin
        $result = app(\App\Services\OrderkuotaService::class)->sendManualStatusToAdmin();

        return response()->json($result);
    }

    /**
     * Display User Management dashboard with 2 tabs.
     */
    public function userManagement()
    {
        // Tab 1: Pendaftar Baru yang belum disetujui (is_verified = 0)
        $newAccounts = User::where('is_verified', false)->orderBy('created_at', 'desc')->get();

        // Tab 2: Buyer yang mengajukan upgrade ke Seller (role = buyer & seller_request = pending)
        $sellerRequests = User::where('role', 'buyer')
                              ->where('seller_request', 'pending')
                              ->orderBy('updated_at', 'asc')
                              ->get();

        // Tab 3: Semua Pengguna (selain admin yang sedang login)
        $allUsers = User::where('id', '!=', auth()->id())->orderBy('name', 'asc')->get();

        return view('admin.users', compact('newAccounts', 'sellerRequests', 'allUsers'));
    }

    /**
     * Approve new registration account.
     */
    public function approveAccount($id)
    {
        $user = User::findOrFail($id);
        $user->update([
            'is_verified' => true,
        ]);

        return redirect()->route('admin.users')->with('success', "Akun {$user->name} berhasil disetujui dan diaktifkan.");
    }

    /**
     * Reject and delete new registration account.
     */
    public function rejectAccount($id)
    {
        $user = User::findOrFail($id);
        $name = $user->name;
        $user->delete();

        return redirect()->route('admin.users')->with('success', "Pendaftaran akun {$name} berhasil ditolak.");
    }

    /**
     * Approve seller upgrade request.
     */
    public function approveSeller($id)
    {
        $user = User::findOrFail($id);
        $user->update([
            'role' => 'seller',
            'seller_request' => 'approved',
        ]);

        return redirect()->route('admin.users')->with('success', "Akun {$user->name} berhasil disetujui sebagai Seller.");
    }

    /**
     * Reject seller upgrade request.
     */
    public function rejectSeller($id)
    {
        $user = User::findOrFail($id);
        $user->update([
            'seller_request' => 'rejected',
        ]);

        return redirect()->route('admin.users')->with('success', "Pengajuan Seller dari {$user->name} telah ditolak.");
    }

    /**
     * Update user role.
     */
    public function updateRole(Request $request, $id)
    {
        $user = User::findOrFail($id);
        
        $request->validate([
            'role' => 'required|in:admin,seller,buyer',
        ]);

        // Cegah admin mengubah rolenya sendiri jika kebetulan masuk ke sini
        if ($user->id === auth()->id()) {
            return redirect()->route('admin.users')->with('error', 'Anda tidak dapat mengubah peran Anda sendiri.');
        }

        $updateData = [
            'role' => $request->role,
        ];

        // Jika role diubah menjadi buyer, reset seller_request ke 'none' agar tombol pengajuan muncul kembali di profile
        if ($request->role === 'buyer') {
            $updateData['seller_request'] = 'none';
        } elseif ($request->role === 'seller') {
            $updateData['seller_request'] = 'approved';
        }

        $user->update($updateData);

        return redirect()->route('admin.users')->with('success', "Peran untuk user {$user->name} berhasil diubah menjadi " . ucfirst($request->role) . ".");
    }

    /**
     * Toggle status (Suspend / Aktifkan).
     */
    public function toggleStatus($id)
    {
        $user = User::findOrFail($id);

        // Cegah mensuspend diri sendiri
        if ($user->id === auth()->id()) {
            return redirect()->route('admin.users')->with('error', 'Anda tidak dapat mensuspend akun Anda sendiri.');
        }

        $newStatus = !$user->is_verified;
        $user->update([
            'is_verified' => $newStatus,
        ]);

        $statusText = $newStatus ? 'diaktifkan kembali' : 'ditangguhkan (suspend)';
        return redirect()->route('admin.users')->with('success', "Akun {$user->name} berhasil {$statusText}.");
    }

    /**
     * Delete user permanently.
     */
    public function deleteUser($id)
    {
        $user = User::findOrFail($id);

        // Cegah menghapus diri sendiri
        if ($user->id === auth()->id()) {
            return redirect()->route('admin.users')->with('error', 'Anda tidak dapat menghapus akun Anda sendiri.');
        }

        $name = $user->name;
        $user->delete();

        return redirect()->route('admin.users')->with('success', "Akun {$name} berhasil dihapus secara permanen.");
    }

    /**
     * Display Account Stocks management page.
     */
    public function accountStocks(Request $request)
    {
        // Get all products that belong to the logged-in seller, or all products if admin
        $productListQuery = Product::withCount(['stocks as ready_stocks_count' => fn ($q) => $q->where('status', 'ready')])
            ->orderBy('name', 'asc');
        if (auth()->user()->role !== 'admin') {
            $productListQuery->where('user_id', auth()->id());
        }
        $products = $productListQuery->get();

        $productId = $request->query('product_id');
        $stocks = collect();

        if ($productId) {
            $product = Product::findOrFail($productId);

            // Authorization check
            if (auth()->user()->role !== 'admin' && $product->user_id !== auth()->id()) {
                return redirect()->route('admin.account_stocks')->with('error', 'Anda tidak memiliki akses untuk mengelola stok produk ini.');
            }

            $stocks = AccountStock::where('product_id', $productId)
                ->orderBy('status', 'asc') // ready first
                ->orderBy('created_at', 'desc')
                ->paginate(15);
        }

        return view('admin.account_stocks', compact('products', 'productId', 'stocks'));
    }

    /**
     * Store new account configurations in bulk.
     */
    public function storeAccountStocks(Request $request)
    {
        $request->validate([
            'product_id' => 'required|exists:products,id',
            'accounts_input' => 'required|string',
        ]);

        $product = Product::findOrFail($request->product_id);

        // Authorization check
        if (auth()->user()->role !== 'admin' && $product->user_id !== auth()->id()) {
            return redirect()->route('admin.account_stocks')->with('error', 'Anda tidak memiliki akses untuk mengelola stok produk ini.');
        }

        $rawInput = $request->accounts_input;

        // Split inputs by blank lines (regex matches two or more newlines with optional spaces)
        $accounts = preg_split('/\r?\n\s*\r?\n/', $rawInput);

        $insertedCount = 0;
        foreach ($accounts as $account) {
            $trimmed = trim($account);
            if (!empty($trimmed)) {
                AccountStock::create([
                    'product_id' => $product->id,
                    'account_data' => $trimmed,
                    'status' => 'ready',
                ]);
                $insertedCount++;
            }
        }

        return redirect()->route('admin.account_stocks', ['product_id' => $product->id])
            ->with('success', "Berhasil menambahkan {$insertedCount} stok akun.");
    }

    /**
     * Delete an account stock.
     */
    public function deleteAccountStock($id)
    {
        $stock = AccountStock::findOrFail($id);

        if ($stock->status === 'sold') {
            return back()->with('error', 'Tidak dapat menghapus akun yang sudah terjual.');
        }

        $product = $stock->product;
        // Authorization check
        if (auth()->user()->role !== 'admin' && $product->user_id !== auth()->id()) {
            return redirect()->route('admin.account_stocks')->with('error', 'Anda tidak memiliki akses untuk mengelola stok produk ini.');
        }

        $productId = $stock->product_id;
        $stock->delete();

        return redirect()->route('admin.account_stocks', ['product_id' => $productId])
            ->with('success', 'Stok akun berhasil dihapus.');
    }

    /**
     * Store a new category via AJAX.
     */
    public function storeCategory(Request $request)
    {
        if (auth()->user()->role !== 'admin') {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $request->validate([
            'name' => 'required|string|max:50|unique:categories,name',
            'type' => 'nullable|string|max:50',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp,svg|max:2048',
        ]);

        $imagePath = null;
        if ($request->hasFile('image')) {
            $imagePath = $request->file('image')->store('categories', 'public');
        }

        \App\Models\Category::create([
            'name' => $request->name,
            'type' => $request->input('type'),
            'image_path' => $imagePath,
        ]);

        $categories = \App\Models\Category::orderBy('sort_order', 'asc')->orderBy('name', 'asc')->get();

        return response()->json([
            'success' => true,
            'categories' => $categories,
        ]);
    }

    /**
     * Update category name or image via AJAX.
     */
    public function updateCategory(Request $request, $id)
    {
        if (auth()->user()->role !== 'admin') {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $category = \App\Models\Category::findOrFail($id);

        $request->validate([
            'name' => 'nullable|string|max:50|unique:categories,name,' . $category->id,
            'type' => 'nullable|string|max:50',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp,svg|max:2048',
        ]);

        if ($request->filled('name')) {
            $category->name = trim($request->name);
        }

        if ($request->has('type')) {
            $category->type = $request->input('type');
        }

        if ($request->hasFile('image')) {
            if ($category->image_path && \Illuminate\Support\Facades\Storage::disk('public')->exists($category->image_path)) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($category->image_path);
            }
            $category->image_path = $request->file('image')->store('categories', 'public');
        } elseif ($request->boolean('remove_image')) {
            if ($category->image_path && \Illuminate\Support\Facades\Storage::disk('public')->exists($category->image_path)) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($category->image_path);
            }
            $category->image_path = null;
        }

        $category->save();

        return response()->json([
            'success' => true,
            'category' => $category,
        ]);
    }

    /**
     * Delete a category via AJAX.
     */
    public function deleteCategory($id)
    {
        if (auth()->user()->role !== 'admin') {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $category = \App\Models\Category::findOrFail($id);
        $category->delete();

        $categories = \App\Models\Category::orderBy('sort_order', 'asc')->orderBy('name', 'asc')->get();

        return response()->json([
            'success' => true,
            'categories' => $categories,
        ]);
    }

    /**
     * Reorder categories via AJAX.
     */
    public function reorderCategories(Request $request)
    {
        if (auth()->user()->role !== 'admin') {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'exists:categories,id',
        ]);

        foreach ($request->ids as $index => $id) {
            \App\Models\Category::where('id', $id)->update(['sort_order' => $index]);
        }

        return response()->json(['success' => true]);
    }

    /**
     * Display VPN Panel management page.
     */
    public function vpnPanel()
    {
        if (auth()->user()->role !== 'admin') {
            return abort(403);
        }
        $servers = \App\Models\VpsServer::orderBy('created_at', 'desc')->get();
        return view('admin.vpn_panel', compact('servers'));
    }

    /**
     * Store new VPS server settings.
     */
    public function storeVpnServer(Request $request)
    {
        if (auth()->user()->role !== 'admin') {
            return abort(403);
        }

        $request->validate([
            'name' => 'required|string|max:255',
            'ip_address' => 'required|string|max:255',
            'ssh_port' => 'required|integer|min:1|max:65535',
            'ssh_username' => 'required|string|max:255',
            'ssh_password' => 'nullable|string',
            'ssh_private_key' => 'nullable|string',
        ]);

        \App\Models\VpsServer::create($request->all());

        return redirect()->route('admin.vpn_panel')->with('success', 'Server VPS berhasil ditambahkan.');
    }

    /**
     * Update VPS server settings.
     */
    public function updateVpnServer(Request $request, $id)
    {
        if (auth()->user()->role !== 'admin') {
            return abort(403);
        }

        $server = \App\Models\VpsServer::findOrFail($id);

        $request->validate([
            'name' => 'required|string|max:255',
            'ip_address' => 'required|string|max:255',
            'ssh_port' => 'required|integer|min:1|max:65535',
            'ssh_username' => 'required|string|max:255',
            'ssh_password' => 'nullable|string',
            'ssh_private_key' => 'nullable|string',
        ]);

        $server->update($request->all());

        return redirect()->route('admin.vpn_panel')->with('success', 'Server VPS berhasil diperbarui.');
    }

    /**
     * Delete VPS server settings.
     */
    public function deleteVpnServer($id)
    {
        if (auth()->user()->role !== 'admin') {
            return abort(403);
        }

        $server = \App\Models\VpsServer::findOrFail($id);
        $server->delete();

        return redirect()->route('admin.vpn_panel')->with('success', 'Server VPS berhasil dihapus.');
    }

    /**
     * Test VPS SSH connection via AJAX.
     */
    public function testVpnServerConnection(Request $request)
    {
        if (auth()->user()->role !== 'admin') {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $request->validate([
            'ip_address' => 'required|string',
            'ssh_port' => 'required|integer',
            'ssh_username' => 'required|string',
            'ssh_password' => 'nullable|string',
            'ssh_private_key' => 'nullable|string',
        ]);

        $service = app(\App\Services\VpsSshService::class);
        $result = $service->testConnection($request->only([
            'ip_address', 'ssh_port', 'ssh_username', 'ssh_password', 'ssh_private_key'
        ]));

        if ($result === true) {
            return response()->json(['success' => true, 'message' => 'Koneksi SSH berhasil terhubung ke server VPS!']);
        }

        return response()->json(['success' => false, 'message' => $result]);
    }

    // =====================================================
    //  KOMISI SELLER
    // =====================================================
    // MANAJEMEN ATUR DISKON PRODUK PER-ROLE
    // =====================================================

    /**
     * Display discount management page.
     */
    public function discounts()
    {
        if (auth()->user()->role !== 'admin') {
            return abort(403);
        }

        $discounts = \App\Models\ProductDiscount::with('product')
            ->orderBy('created_at', 'desc')
            ->get();

        $products = Product::orderBy('name', 'asc')->get();

        return view('admin.discounts', compact('discounts', 'products'));
    }

    /**
     * Store a new product discount rule.
     */
    public function storeDiscount(Request $request)
    {
        if (auth()->user()->role !== 'admin') {
            return abort(403);
        }

        $request->validate([
            'product_id' => 'required|exists:products,id|unique:product_discounts,product_id',
            'discount_amount' => 'required|numeric|min:1',
            'roles' => 'required|array|min:1',
            'roles.*' => 'in:buyer,seller,admin',
            'payment_methods' => 'required|array|min:1',
            'payment_methods.*' => 'in:qris,balance',
        ], [
            'product_id.unique' => 'Produk ini sudah memiliki aturan diskon. Silakan edit aturan yang sudah ada.',
            'roles.required' => 'Pilih minimal satu role yang berhak mendapatkan diskon.',
            'roles.min' => 'Pilih minimal satu role yang berhak mendapatkan diskon.',
            'payment_methods.required' => 'Pilih minimal satu metode pembayaran untuk diskon ini.',
            'payment_methods.min' => 'Pilih minimal satu metode pembayaran untuk diskon ini.',
        ]);

        $product = Product::findOrFail($request->product_id);
        if ($request->discount_amount > $product->price) {
            return redirect()->route('admin.discounts')
                ->with('error', 'Potongan diskon tidak boleh melebihi harga produk (Rp ' . number_format($product->price, 0, ',', '.') . ').')
                ->withInput();
        }

        \App\Models\ProductDiscount::create([
            'product_id' => $request->product_id,
            'discount_amount' => $request->discount_amount,
            'roles' => $request->roles,
            'payment_methods' => $request->payment_methods,
            'is_active' => true,
        ]);

        return redirect()->route('admin.discounts')
            ->with('success', 'Aturan diskon berhasil ditambahkan.');
    }

    /**
     * Update discount amount & roles.
     */
    public function updateDiscount(Request $request, $id)
    {
        if (auth()->user()->role !== 'admin') {
            return abort(403);
        }

        $discount = \App\Models\ProductDiscount::with('product')->findOrFail($id);

        $request->validate([
            'discount_amount' => 'required|numeric|min:1',
            'roles' => 'required|array|min:1',
            'roles.*' => 'in:buyer,seller,admin',
            'payment_methods' => 'required|array|min:1',
            'payment_methods.*' => 'in:qris,balance',
        ], [
            'roles.required' => 'Pilih minimal satu role yang berhak mendapatkan diskon.',
            'roles.min' => 'Pilih minimal satu role yang berhak mendapatkan diskon.',
            'payment_methods.required' => 'Pilih minimal satu metode pembayaran untuk diskon ini.',
            'payment_methods.min' => 'Pilih minimal satu metode pembayaran untuk diskon ini.',
        ]);

        if ($discount->product && $request->discount_amount > $discount->product->price) {
            return redirect()->route('admin.discounts')
                ->with('error', 'Potongan diskon tidak boleh melebihi harga produk (Rp ' . number_format($discount->product->price, 0, ',', '.') . ').');
        }

        $discount->update([
            'discount_amount' => $request->discount_amount,
            'roles' => $request->roles,
            'payment_methods' => $request->payment_methods,
        ]);

        return redirect()->route('admin.discounts')
            ->with('success', 'Aturan diskon berhasil diperbarui.');
    }

    /**
     * Delete a discount rule.
     */
    public function deleteDiscount($id)
    {
        if (auth()->user()->role !== 'admin') {
            return abort(403);
        }

        $discount = \App\Models\ProductDiscount::findOrFail($id);
        $discount->delete();

        return redirect()->route('admin.discounts')
            ->with('success', 'Aturan diskon berhasil dihapus.');
    }

    /**
     * Toggle discount active/inactive.
     */
    public function toggleDiscount($id)
    {
        if (auth()->user()->role !== 'admin') {
            return abort(403);
        }

        $discount = \App\Models\ProductDiscount::findOrFail($id);
        $discount->update([
            'is_active' => !$discount->is_active,
        ]);

        $statusText = $discount->is_active ? 'diaktifkan' : 'dinonaktifkan';
        return redirect()->route('admin.discounts')
            ->with('success', "Aturan diskon berhasil {$statusText}.");
    }

    /**
     * View complaints for seller or admin.
     */
    public function complaints()
    {
        $user = auth()->user();
        $isAdmin = $user->role === 'admin';

        $query = \App\Models\Complaint::with(['order.product', 'user']);

        if (!$isAdmin) {
            // Seller: only view complaints on their own products
            $query->whereHas('order.product', function ($q) use ($user) {
                $q->where('user_id', $user->id);
            });
        }

        $complaints = $query->orderBy('created_at', 'desc')->paginate(15);
        $title = 'Kelola Komplain';

        return view('admin.complaints', compact('complaints', 'title'));
    }

    /**
     * Resolve (Approve) buyer complaint and refund money.
     */
    public function resolveComplaint(Request $request, $id)
    {
        $complaint = \App\Models\Complaint::findOrFail($id);
        $order = $complaint->order;
        $user = auth()->user();

        // Authorization check
        $isSeller = $order->product && $order->product->user_id === $user->id;
        if ($user->role !== 'admin' && !$isSeller) {
            return abort(403, 'Akses Ditolak.');
        }

        if ($complaint->status !== 'pending') {
            return redirect()->back()->with('error', 'Komplain sudah diproses sebelumnya.');
        }

        DB::transaction(function () use ($complaint, $order) {
            $complaint->update(['status' => 'resolved']);
            
            // Set order status to gagal
            $order->status = 'gagal';
            $order->save();

            // Deduct escrow amount from seller's held_balance if it was disputed or held
            if (in_array($order->escrow_status, ['held', 'disputed'])) {
                $sellerId = $order->product ? $order->product->user_id : null;
                if ($sellerId) {
                    $sellerBalance = \App\Models\UserBalance::where('user_id', $sellerId)->lockForUpdate()->first();
                    if ($sellerBalance) {
                        $newHeld = max(0, $sellerBalance->held_balance - $order->escrow_amount);
                        $sellerBalance->update(['held_balance' => $newHeld]);
                    }
                }
            }
            $order->escrow_status = 'none';
            $order->save();

            // Refund the buyer if paid via balance
            if ($order->payment_method === 'balance' && $order->user_id) {
                $buyer = \App\Models\User::find($order->user_id);
                if ($buyer) {
                    $buyerBalance = \App\Models\UserBalance::where('user_id', $buyer->id)->lockForUpdate()->first();
                    if (!$buyerBalance) {
                        $buyerBalance = $buyer->getOrCreateBalance();
                        $buyerBalance = \App\Models\UserBalance::where('user_id', $buyer->id)->lockForUpdate()->first();
                    }
                    $balanceBefore = $buyerBalance->balance;
                    $buyerBalance->increment('balance', $order->total_amount);
                    $buyerBalance->refresh();

                    // Record transaction log
                    \App\Models\BalanceTransaction::create([
                        'user_id' => $buyer->id,
                        'type' => 'topup',
                        'amount' => $order->total_amount,
                        'balance_before' => $balanceBefore,
                        'balance_after' => $buyerBalance->balance,
                        'description' => 'Refund komplain disetujui: ' . ($order->product->name ?? 'Produk'),
                        'reference_id' => $order->id,
                        'status' => 'success',
                    ]);
                }
            }
        });

        return redirect()->back()->with('success', 'Komplain berhasil disetujui. Dana telah dikembalikan ke pembeli.');
    }

    /**
     * Reject buyer complaint.
     */
    public function rejectComplaint(Request $request, $id)
    {
        $complaint = \App\Models\Complaint::findOrFail($id);
        $order = $complaint->order;
        $user = auth()->user();

        // Authorization check
        $isSeller = $order->product && $order->product->user_id === $user->id;
        if ($user->role !== 'admin' && !$isSeller) {
            return abort(403, 'Akses Ditolak.');
        }

        if ($complaint->status !== 'pending') {
            return redirect()->back()->with('error', 'Komplain sudah diproses sebelumnya.');
        }

        DB::transaction(function () use ($complaint, $order) {
            $complaint->update(['status' => 'rejected']);

            // Release escrow balance to seller active balance
            if (in_array($order->escrow_status, ['held', 'disputed'])) {
                $sellerId = $order->product ? $order->product->user_id : null;
                if ($sellerId) {
                    $sellerBalance = \App\Models\UserBalance::where('user_id', $sellerId)->lockForUpdate()->first();
                    if ($sellerBalance) {
                        $newHeld = max(0, $sellerBalance->held_balance - $order->escrow_amount);
                        $sellerBalance->update(['held_balance' => $newHeld]);
                    }
                }
            }
            $order->escrow_status = 'released';
            $order->escrow_released_at = now();

            // Set order status to proses if still success/paid
            if ($order->status === 'success' || $order->status === 'paid') {
                $order->status = 'proses';
            }

            $order->save();
        });

    }


    /**
     * Show WhatsApp Bot management panel.
     */
    public function whatsappPanel(Request $request)
    {
        $whatsappService = app(\App\Services\WhatsappService::class);
        $conn = $whatsappService->getConnectionStatus();

        return view('admin.whatsapp', [
            'status' => $conn['status'],
            'qr' => $conn['qr'],
            'online' => $conn['online'],
            'apiUrl' => $whatsappService->getApiUrl(),
            'botEnabled' => \App\Models\Setting::get('whatsapp_bot_enabled', '0'),
            'otpEnabled' => \App\Models\Setting::get('whatsapp_bot_otp_enabled', '0'),
            'adminPhone' => \App\Models\Setting::get('whatsapp_bot_admin_phone', ''),
            'groupId' => \App\Models\Setting::get('whatsapp_bot_group_id', ''),
            'autoMessages' => \App\Services\WhatsappService::getAutomatedMessageCatalog(),
            'autoMessageSettings' => $whatsappService->getAutoNotificationSettings(),
        ]);
    }

    /**
     * Update WhatsApp automated message delivery targets (WhatsApp Admin / Selected Group).
     */
    public function updateWhatsappAutoMessages(Request $request)
    {
        $submitted = $request->input('auto_messages', []);
        if (!is_array($submitted)) {
            $submitted = [];
        }

        foreach (\App\Services\WhatsappService::getAutomatedMessageCatalog() as $item) {
            $key = $item['key'];
            $adminVal = !empty($submitted[$key]['admin']) ? '1' : '0';
            $groupVal = !empty($submitted[$key]['group']) ? '1' : '0';

            \App\Models\Setting::set("whatsapp_auto_{$key}_admin", $adminVal);
            \App\Models\Setting::set("whatsapp_auto_{$key}_group", $groupVal);
        }

        return redirect()->back()->with('success', 'Pengaturan tujuan pengiriman pesan otomatis berhasil disimpan!');
    }

    /**
     * Update WhatsApp Bot settings.
     */
    public function updateWhatsappSettings(Request $request)
    {
        $request->validate([
            'whatsapp_bot_enabled' => 'required|in:0,1',
            'whatsapp_bot_otp_enabled' => 'required|in:0,1',
            'whatsapp_bot_admin_phone' => 'nullable|string|max:30',
            'whatsapp_bot_group_id' => 'nullable|string|max:255',
            'whatsapp_bot_api_url' => 'required|url|max:255',
        ]);

        \App\Models\Setting::set('whatsapp_bot_enabled', $request->whatsapp_bot_enabled);
        \App\Models\Setting::set('whatsapp_bot_otp_enabled', $request->whatsapp_bot_otp_enabled);
        \App\Models\Setting::set('whatsapp_bot_admin_phone', $request->whatsapp_bot_admin_phone);
        \App\Models\Setting::set('whatsapp_bot_group_id', $request->whatsapp_bot_group_id);
        \App\Models\Setting::set('whatsapp_bot_api_url', $request->whatsapp_bot_api_url);

        return redirect()->back()->with('success', 'Konfigurasi WhatsApp Bot berhasil disimpan!');
    }

    /**
     * Disconnect/logout the WhatsApp gateway.
     */
    public function whatsappDisconnect(Request $request)
    {
        $whatsappService = app(\App\Services\WhatsappService::class);
        $success = $whatsappService->disconnect();

        if ($success) {
            return redirect()->back()->with('success', 'Sesi bot WhatsApp berhasil diputuskan!');
        }
        return redirect()->back()->with('error', 'Gagal memutuskan sesi bot WhatsApp atau gateway offline.');
    }

    /**
     * Get list of WhatsApp groups via backend proxy.
     */
    public function whatsappGetGroups()
    {
        $whatsappService = app(\App\Services\WhatsappService::class);
        $apiUrl = rtrim($whatsappService->getApiUrl(), '/');

        try {
            $response = \Illuminate\Support\Facades\Http::timeout(6)
                ->withoutVerifying()
                ->get("{$apiUrl}/groups");

            if ($response->successful()) {
                return response()->json($response->json());
            }

            return response()->json([
                'success' => false,
                'error' => 'Gateway merespons dengan status ' . $response->status()
            ], 400);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Koneksi ke gateway gagal: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Broadcast a message to the configured WhatsApp group.
     */
    public function whatsappBroadcastGroup(Request $request)
    {
        $request->validate([
            'message' => 'required|string',
            'group_id' => 'nullable|string',
        ]);

        $whatsappService = app(\App\Services\WhatsappService::class);
        $groupId = $request->group_id ?: $whatsappService->getGroupId();

        if (empty($groupId)) {
            return response()->json([
                'success' => false,
                'error' => 'ID Grup WhatsApp belum diatur. Silakan pilih atau isi ID grup terlebih dahulu.',
            ], 422);
        }

        $apiUrl = rtrim($whatsappService->getApiUrl(), '/');

        try {
            $response = \Illuminate\Support\Facades\Http::timeout(12)
                ->withoutVerifying()
                ->post("{$apiUrl}/send-group-message", [
                    'groupId' => $groupId,
                    'message' => $request->message,
                ]);

            if ($response->successful()) {
                return response()->json($response->json());
            }

            return response()->json([
                'success' => false,
                'error' => $response->json('error') ?? 'Gagal mengirim ke grup (Status ' . $response->status() . ')',
            ], 400);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Koneksi ke gateway gagal: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Send test WhatsApp message from admin panel via backend proxy.
     */
    public function whatsappTestSend(Request $request)
    {
        $request->validate([
            'phone' => 'required|string',
            'message' => 'required|string',
        ]);

        $whatsappService = app(\App\Services\WhatsappService::class);
        $phone = preg_replace('/[^0-9]/', '', $request->phone);
        if (str_starts_with($phone, '0')) {
            $phone = '62' . substr($phone, 1);
        }

        try {
            $apiUrl = rtrim($whatsappService->getApiUrl(), '/');
            $response = \Illuminate\Support\Facades\Http::timeout(10)
                ->withoutVerifying()
                ->post("{$apiUrl}/send-message", [
                    'phone' => $phone,
                    'message' => $request->message,
                ]);

            if ($response->successful()) {
                return response()->json($response->json());
            }

            return response()->json([
                'success' => false,
                'error' => $response->json('error') ?? 'Gagal menghubungi gateway (Status ' . $response->status() . ')',
            ], 400);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Koneksi ke gateway gagal: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get connection status for AJAX polling.
     */
    public function whatsappStatusAjax()
    {
        $whatsappService = app(\App\Services\WhatsappService::class);
        return response()->json($whatsappService->getConnectionStatus());
    }

}
