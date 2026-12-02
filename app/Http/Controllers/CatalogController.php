<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Product;
use App\Models\Order;
use App\Models\Setting;
use App\Services\QrisService;
use App\Services\TelegramService;
use Illuminate\Support\Str;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

class CatalogController extends Controller
{
    protected $telegramService;

    public function __construct(TelegramService $telegramService)
    {
        $this->telegramService = $telegramService;
    }
    /**
     * Show the product catalog.
     */
    public function index(Request $request)
    {
        $user = auth()->user();

        // Filter visibilitas produk sesuai role user
        $applyVisibility = function ($q) use ($user) {
            if (!$user || $user->role === 'buyer') {
                $q->where(function ($sub) {
                    $sub->where('visibility', 'all')->orWhereNull('visibility');
                });
            } elseif ($user->role === 'seller') {
                $q->whereIn('visibility', ['all', 'admin_seller']);
            }
        };

        $categories = \App\Models\Category::withCount(['products as visible_products_count' => $applyVisibility])
            ->orderBy('sort_order', 'asc')
            ->orderBy('name', 'asc')
            ->get();

        $selectedCategory = null;
        $products = collect();

        if ($request->filled('category_id')) {
            $selectedCategory = $categories->firstWhere('id', (int) $request->category_id);

            $query = Product::with(['discount', 'seller'])
                ->withCount(['stocks as ready_stocks_count' => fn ($q) => $q->where('status', 'ready')])
                ->where('category_id', $request->category_id);
            $applyVisibility($query);
            $products = $query->get();
        }

        $qris_configured = !empty(Setting::get('qris_static_string'));

        return view('catalog', compact('products', 'categories', 'selectedCategory', 'qris_configured'));
    }

    /**
     * Create a new order (Beli).
     */
    public function buy(Request $request)
    {
        $product = Product::findOrFail($request->product_id);
        $isPreorder = ($product->status === 'close' && !empty($product->orderkuota_product_code));

        if (!$request->filled('email_or_whatsapp') && auth()->check()) {
            $request->merge([
                'email_or_whatsapp' => auth()->user()->email ?: auth()->user()->phone,
            ]);
        }

        $rules = [
            'product_id' => 'required|exists:products,id',
            'email_or_whatsapp' => 'required|string|max:255',
            'payment_method' => 'nullable|in:qris,balance',
        ];

        if ($isPreorder) {
            $rules['preorder_name'] = 'required|string|max:255';
        } else {
            $rules['preorder_name'] = 'nullable|string|max:255';
        }

        // Validasi Nomor HP Tujuan / ID Pelanggan secara dinamis untuk produk supplier (pulsa/kuota)
        if (!empty($product->orderkuota_product_code)) {
            // Normalisasi otomatis: buang karakter non-angka & ubah awalan 62 / 8 menjadi 08
            $normalizedTarget = preg_replace('/[^0-9]/', '', (string) $request->input('target_phone', ''));
            if (str_starts_with($normalizedTarget, '628')) {
                $normalizedTarget = '0' . substr($normalizedTarget, 2);
            } elseif (str_starts_with($normalizedTarget, '8') && strlen($normalizedTarget) >= 9) {
                $normalizedTarget = '0' . $normalizedTarget;
            }
            $request->merge(['target_phone' => $normalizedTarget]);

            $rules['target_phone'] = 'required|regex:/^[0-9]+$/|min:10|max:13';
        } else {
            $rules['target_phone'] = 'nullable|string|max:255';
        }

        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => $validator->errors()->first(),
                ], 422);
            }
            return redirect()->back()->withErrors($validator)->withInput();
        }

        $paymentMethod = $request->payment_method ?? 'qris';

        if ($product->cekStok() <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'Stok produk ini sedang habis.',
            ], 422);
        }

        if ($product->status === 'close') {
            if (empty($product->orderkuota_product_code)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Produk ini sedang ditutup oleh supplier.',
                ], 422);
            }
        }

        // === BALANCE PAYMENT ===
        if ($paymentMethod === 'balance') {
            $user = auth()->user();
            $price = $product->getFinalPriceForUser($user, 'balance');
            $orderId = 'ORD-' . strtoupper(Str::random(8));

            // Mode "deferred": pesanan dibuat & saldo dipotong dulu, proses akun VPN / penerusan pesanan
            // dijalankan setelah respons dikirim agar pembeli bisa melihat progres real-time di layar.
            $deferred = !$isPreorder
                && (!empty($product->vps_server_id) || !empty($product->orderkuota_product_code));

            try {
                $order = \Illuminate\Support\Facades\DB::transaction(function () use ($orderId, $user, $product, $request, $price, $isPreorder, $deferred) {
                    // Lock the user balance row
                    $balanceRecord = \App\Models\UserBalance::where('user_id', $user->id)->lockForUpdate()->first();
                    if (!$balanceRecord) {
                        $balanceRecord = $user->getOrCreateBalance();
                        $balanceRecord = \App\Models\UserBalance::where('user_id', $user->id)->lockForUpdate()->first();
                    }

                    // Check balance inside the transaction
                    if ($balanceRecord->balance < $price) {
                        throw new \Exception('Saldo tidak cukup. Saldo Anda: Rp ' . number_format($balanceRecord->balance, 0, ',', '.') . ', Harga: Rp ' . number_format($price, 0, ',', '.'));
                    }

                    // Verify stock inside the transaction for limited products
                    if ($product->stock > 0 && !$product->stocks()->where('status', 'ready')->exists()) {
                        $prod = \App\Models\Product::where('id', $product->id)->lockForUpdate()->first();
                        if ($prod->stock <= 0) {
                            throw new \Exception('Stok produk ini sedang habis.');
                        }
                    }

                    // Deduct balance
                    $balanceBefore = $balanceRecord->balance;
                    $balanceRecord->decrement('balance', $price);
                    $balanceRecord->refresh();

                    // Create balance transaction
                    \App\Models\BalanceTransaction::create([
                        'user_id' => $user->id,
                        'type' => 'purchase',
                        'amount' => $price,
                        'balance_before' => $balanceBefore,
                        'balance_after' => $balanceRecord->balance,
                        'description' => 'Pembelian: ' . $product->name,
                        'reference_id' => $orderId,
                        'status' => 'success',
                    ]);

                    // Create the order (paid immediately)
                    $isH2H = !empty($product->orderkuota_product_code);
                    $modalSnapshot = (int) ($product->harga_modal ?? 0);
                    $order = Order::create([
                        'id' => $orderId,
                        'user_id' => $user->id,
                        'product_id' => $product->id,
                        'email_or_whatsapp' => $request->email_or_whatsapp,
                        'customer_name' => $isPreorder ? $request->preorder_name : null,
                        'target_phone' => $request->target_phone,
                        'base_amount' => $price,
                        'unique_code' => 0,
                        'total_amount' => $price,
                        'cost_price' => $modalSnapshot,
                        'profit' => (int) $price - $modalSnapshot,
                        'status' => ($isPreorder || $isH2H || $deferred) ? 'proses' : 'sukses',
                        'fulfillment_stage' => $deferred ? 'queued' : null,
                        'is_preorder' => $isPreorder,
                        'payment_method' => 'balance',
                        'qris_payload' => null,
                        'vpn_config' => $product->config_template,
                        'expired_at' => null,
                    ]);

                    $order->processEscrowAndNotification();

                    // Assign local account stock if product uses dynamic stock
                    if ($product->stocks()->where('status', 'ready')->exists()) {
                        $stock = \App\Models\AccountStock::where('product_id', $product->id)
                            ->where('status', 'ready')
                            ->lockForUpdate()
                            ->first();

                        if (!$stock) {
                            throw new \Exception('Stok akun untuk produk ini sedang habis.');
                        }

                        $stock->update([
                            'status' => 'sold',
                            'order_id' => $order->id,
                        ]);
                        $order->vpn_config = $stock->account_data;
                        $order->save();
                    }

                    if (!$isPreorder && !$deferred && $product->vps_server_id) {
                        app(\App\Services\VpsSshService::class)->createVpnAccount($order);
                        $order->save();
                    }

                    // Decrement product stock if not unlimited
                    if ($product->stock > 0) {
                        if (!$product->stocks()->where('status', 'ready')->exists()) {
                            $prod = \App\Models\Product::where('id', $product->id)->lockForUpdate()->first();
                            if ($prod && $prod->stock > 0) {
                                $prod->decrement('stock');
                            }
                        }
                    }

                    // Seller commissions replaced by role-based product discounts
                    // \App\Models\SellerCommission::processForOrder($order);

                    return $order;
                });

                // Eksekusi request H2H ke OKEConnect di luar DB transaction agar evaluasi & auto-refund tidak terkunci transaksi luar
                if ($order && !$isPreorder && !$deferred && !empty($product->orderkuota_product_code)) {
                    app(\App\Services\OrderkuotaService::class)->kirimPesananKeOrderkuota($order->id);
                    $order->refresh();
                }

                // Mode deferred: jalankan pemenuhan pesanan SETELAH respons terkirim ke browser
                if ($order && $deferred) {
                    $deferredOrderId = $order->id;
                    app()->terminating(function () use ($deferredOrderId) {
                        try {
                            $fulfillment = app(\App\Services\OrderFulfillmentService::class);
                            $final = $fulfillment->fulfill($deferredOrderId);
                            if ($final && !app()->runningUnitTests()) {
                                $fulfillment->notifyAdminAfterBalancePurchase($final);
                            }
                        } catch (\Throwable $e) {
                            \Illuminate\Support\Facades\Log::error("CatalogController: pemenuhan pesanan {$deferredOrderId} error: " . $e->getMessage());
                            $stuck = Order::with('product')->find($deferredOrderId);
                            if ($stuck && $stuck->fulfillment_stage === 'queued') {
                                $stuck->refundToBuyer('Terjadi kesalahan sistem saat memproses pesanan.', 'gagal');
                            }
                        }
                    });
                }

                if ($order && in_array($order->status, ['gagal', 'failed'])) {
                    return response()->json([
                        'success' => false,
                        'refunded' => true,
                        'order_id' => $order->id,
                        'reason' => $order->getBuyerSafeFailureReason(),
                        'message' => 'Transaksi gagal diproses. Saldo Anda telah dikembalikan otomatis ke akun.',
                    ], 422);
                }

                if ($order && $order->is_preorder) {
                    try {
                        app(\App\Services\TelegramService::class)->sendAdminPreorderNotification($order);
                    } catch (\Exception $e) {
                        \Illuminate\Support\Facades\Log::error("CatalogController: Gagal mengirim notifikasi pre-order ke Telegram: " . $e->getMessage());
                    }
                    if (!app()->runningUnitTests()) {
                        try {
                            app(\App\Services\WhatsappService::class)->sendAutomatedNotification(
                                'preorder_received',
                                \App\Services\WhatsappService::formatPreorderMessage($order, false)
                            );
                        } catch (\Throwable $e) {
                            \Illuminate\Support\Facades\Log::error("CatalogController: Gagal mengirim notifikasi pre-order ke WhatsApp: " . $e->getMessage());
                        }
                    }
                } elseif ($order && !$deferred && !app()->runningUnitTests()) {
                    try {
                        $telegramService = app(\App\Services\TelegramService::class);
                        $adminId = env('TELEGRAM_ADMIN_ID') ?: config('services.telegram.admin_id', '6515967618');
                        if ($adminId) {
                            $formattedAmount = number_format($order->total_amount, 0, ',', '.');
                            $productName = $product->name ?? 'Produk';
                            $statusHeading = $order->status === 'sukses'
                                ? '✅ *Transaksi Saldo Sukses*'
                                : '⏳ *Transaksi Saldo Diproses H2H*';
                            $statusDesc = $order->status === 'sukses'
                                ? 'Pembayaran menggunakan *Saldo Akun* berhasil dan pesanan telah selesai diproses.'
                                : 'Pembayaran menggunakan *Saldo Akun* berhasil dan pesanan sedang diproses di OKEConnect (menunggu callback konfirmasi).';
                            $text = "{$statusHeading}\n\n"
                                  . "📦 *ID Order:* `{$order->id}`\n"
                                  . "🛍️ *Produk:* {$productName}\n"
                                  . "💰 *Nominal:* Rp {$formattedAmount}\n"
                                  . "👤 *Pelanggan:* {$order->email_or_whatsapp}\n\n"
                                  . $statusDesc;
                            $telegramService->sendMessage($adminId, $text);
                        }
                    } catch (\Exception $e) {
                        \Illuminate\Support\Facades\Log::error("CatalogController: Gagal mengirim notifikasi transaksi saldo ke Telegram: " . $e->getMessage());
                    }
                    if ($order->status === 'sukses') {
                        try {
                            app(\App\Services\WhatsappService::class)->sendAutomatedNotification(
                                'order_success',
                                \App\Services\WhatsappService::formatOrderSuccessMessage($order, 'Saldo Akun')
                            );
                        } catch (\Throwable $e) {
                            \Illuminate\Support\Facades\Log::error("CatalogController: Gagal mengirim notifikasi transaksi saldo ke WhatsApp: " . $e->getMessage());
                        }
                    }
                }
            } catch (\Exception $e) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }

            $responseData = [
                'success' => true,
                'payment_method' => 'balance',
                'order' => [
                    'id' => $order->id,
                    'product_name' => $product->name,
                    'email_or_whatsapp' => $order->email_or_whatsapp,
                    'total_amount' => $order->total_amount,
                    'status' => $order->status,
                    'vpn_config' => $order->vpn_config,
                    'success_instruction' => $product->success_instruction,
                ],
            ];

            if ($deferred) {
                $responseData['deferred'] = true;
                $responseData['progress'] = $order->toProgressPayload();
            }

            return response()->json($responseData);
        }

        // === QRIS PAYMENT (existing flow) ===
        // Get static QRIS
        $staticQris = Setting::get('qris_static_string');
        if (empty($staticQris)) {
            return response()->json([
                'success' => false,
                'message' => 'Metode pembayaran QRIS belum dikonfigurasi oleh admin.',
            ], 500);
        }

        // Generate a unique code (1 - 99) that does not clash with active pending orders for this product
        $usedCodes = Order::where('product_id', $product->id)
            ->whereIn('status', ['pending', 'pending_manual'])
            ->where('expired_at', '>', Carbon::now())
            ->pluck('unique_code')
            ->toArray();

        $availableCodes = array_diff(range(1, 99), $usedCodes);

        if (empty($availableCodes)) {
            return response()->json([
                'success' => false,
                'message' => 'Terlalu banyak pesanan pending. Silakan coba lagi beberapa saat lagi.',
            ], 422);
        }

        // Pick a random code
        $effectivePrice = $product->getFinalPriceForUser(auth()->user(), 'qris');
        $uniqueCode = $availableCodes[array_rand($availableCodes)];
        $totalAmount = $effectivePrice + $uniqueCode;

        // Generate dynamic QRIS string
        $qrisPayload = QrisService::generateDynamicQris($staticQris, $totalAmount);

        // Generate clean Order ID
        $orderId = 'ORD-' . strtoupper(Str::random(8));

        // Create the order
        $modalSnapshot = (int) ($product->harga_modal ?? 0);
        $order = Order::create([
            'id' => $orderId,
            'user_id' => auth()->id(),
            'product_id' => $product->id,
            'email_or_whatsapp' => $request->email_or_whatsapp,
            'customer_name' => $isPreorder ? $request->preorder_name : null,
            'target_phone' => $request->target_phone,
            'base_amount' => $effectivePrice,
            'unique_code' => $uniqueCode,
            'total_amount' => $totalAmount,
            'cost_price' => $modalSnapshot,
            'profit' => (int) $totalAmount - $modalSnapshot,
            'status' => 'pending',
            'is_preorder' => $isPreorder,
            'payment_method' => 'qris',
            'qris_payload' => $qrisPayload,
            'vpn_config' => $product->config_template,
            'expired_at' => Carbon::now()->addMinutes(30),
        ]);

        // Kirim notifikasi ke Telegram Admin (gunakan dispatchAfterResponse di production agar tidak bergantung pada daemon queue worker)
        if (app()->runningUnitTests()) {
            \App\Jobs\SendTelegramNotificationJob::dispatch($order->id, $order->total_amount, $order->email_or_whatsapp);
        } else {
            \App\Jobs\SendTelegramNotificationJob::dispatchAfterResponse($order->id, $order->total_amount, $order->email_or_whatsapp);
        }

        return response()->json([
            'success' => true,
            'payment_method' => 'qris',
            'order' => [
                'id' => $order->id,
                'product_name' => $product->name,
                'email_or_whatsapp' => $order->email_or_whatsapp,
                'total_amount' => $order->total_amount,
                'qris_payload' => $order->qris_payload,
                'expired_at' => $order->expired_at->toIso8601String(),
                'server_time' => Carbon::now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * Polling endpoint to check order status.
     */
    public function checkStatus($id)
    {
        $order = Order::findOrFail($id);

        // Auto expire if pending/pending_manual and past expiration time
        if (in_array($order->status, ['pending', 'pending_manual']) && $order->expired_at && $order->expired_at->isPast()) {
            $order->update(['status' => 'expired']);
        }

        return response()->json($order->toProgressPayload());
    }

    /**
     * Download the VPN configuration file.
     */
    public function download($id)
    {
        $order = Order::findOrFail($id);

        if (!in_array($order->status, ['success', 'paid', 'sukses'])) {
            return abort(403, 'Akses ditolak. Pembayaran belum sukses.');
        }

        if (empty($order->vpn_config)) {
            return abort(404, 'File konfigurasi VPN tidak ditemukan.');
        }

        $filename = 'VPN-' . Str::slug($order->product->name) . '-' . $order->id . '.ovpn';

        return response($order->vpn_config)
            ->header('Content-Type', 'application/octet-stream')
            ->header('Content-Disposition', 'attachment; filename="' . $filename . '"');
    }

    /**
     * Show buyer's order history.
     */
    public function history()
    {
        $user = auth()->user();

        // Generate variations of email and phone to catch all matching orders
        $variations = [
            $user->email,
            strtolower($user->email),
        ];

        if (!empty($user->phone)) {
            $rawPhone = preg_replace('/[^0-9]/', '', $user->phone);
            if (!empty($rawPhone)) {
                $basePhone = $rawPhone;
                if (str_starts_with($rawPhone, '62')) {
                    $basePhone = substr($rawPhone, 2);
                } elseif (str_starts_with($rawPhone, '0')) {
                    $basePhone = substr($rawPhone, 1);
                }

                $variations[] = $user->phone;
                $variations[] = $rawPhone;
                $variations[] = '0' . $basePhone;
                $variations[] = '62' . $basePhone;
                $variations[] = '+' . '62' . $basePhone;
                $variations[] = $basePhone;
            }
        }

        // Clean unique variations
        $variations = array_unique(array_filter($variations));

        $orders = Order::with(['product', 'complaints'])
            ->where(function ($query) use ($user, $variations) {
                $query->where('user_id', $user->id)
                      ->orWhereIn('email_or_whatsapp', $variations);
            })
            ->where(function ($query) {
                $query->whereNull('payment_method')
                      ->orWhere('payment_method', '!=', 'topup_balance');
            })
            ->where('id', 'not like', 'TOP-%')
            ->orderBy('created_at', 'desc')
            ->paginate(15);

        return view('orders.history', compact('orders'));
    }

    /**
     * Store a buyer's complaint for an order.
     */
    public function storeComplaint(Request $request, $id)
    {
        $request->validate([
            'reason' => 'required|string|min:5|max:1000',
        ]);

        $order = Order::findOrFail($id);

        if ($order->user_id !== auth()->id() && $order->email_or_whatsapp !== auth()->user()->email && $order->email_or_whatsapp !== auth()->user()->phone) {
            return redirect()->back()->with('error', 'Akses ditolak. Anda tidak berhak mengajukan komplain untuk order ini.');
        }

        if (!in_array($order->status, ['success', 'paid', 'proses', 'sukses'])) {
            return redirect()->back()->with('error', 'Hanya pesanan sukses atau sedang diproses yang dapat dikomplain.');
        }

        $existing = \App\Models\Complaint::where('order_id', $order->id)
            ->whereIn('status', ['pending', 'resolved'])
            ->exists();

        if ($existing) {
            return redirect()->back()->with('error', 'Komplain untuk pesanan ini sudah diajukan sebelumnya.');
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($order, $request) {
            \App\Models\Complaint::create([
                'order_id' => $order->id,
                'user_id' => auth()->id(),
                'reason' => $request->reason,
                'status' => 'pending',
            ]);

            if ($order->escrow_status === 'held') {
                $order->escrow_status = 'disputed';
                $order->save();
            }
        });

        return redirect()->back()->with('success', 'Komplain Anda berhasil diajukan dan sedang ditinjau.');
    }

    /**
     * Cancel a pending order.
     */
    public function cancelOrder($id)
    {
        $order = Order::findOrFail($id);
        $user = auth()->user();

        // Only the order owner can cancel
        if ($order->user_id !== $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki izin untuk membatalkan pesanan ini.',
            ], 403);
        }

        // Only pending or pending_manual orders can be cancelled
        if (!in_array($order->status, ['pending', 'pending_manual'])) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya pesanan dengan status pending yang dapat dibatalkan.',
            ], 422);
        }

        // Rate limit: max 2 consecutive cancellations per user within 10 minutes
        $cacheKey = "cancel_count:{$user->id}";
        $cancelCount = (int) Cache::get($cacheKey, 0);

        if ($cancelCount >= 2) {
            return response()->json([
                'success' => false,
                'message' => 'Anda telah membatalkan terlalu banyak pesanan. Silakan tunggu 10 menit sebelum mencoba lagi.',
            ], 429);
        }

        $order->update(['status' => 'dibatalkan']);

        Cache::put($cacheKey, $cancelCount + 1, now()->addMinutes(10));

        return response()->json([
            'success' => true,
            'message' => 'Pesanan berhasil dibatalkan.',
        ]);
    }

    /**
     * Check payment status and notify admin via Telegram.
     */
    public function checkPayment($id)
    {
        $order = Order::findOrFail($id);
        $user = auth()->user();

        // Only the order owner can check
        if ($order->user_id !== $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki izin untuk memeriksa pesanan ini.',
            ], 403);
        }

        // Rate limit: once per 30 seconds per order
        $cacheKey = "check_payment:{$order->id}";
        if (Cache::has($cacheKey)) {
            return response()->json([
                'success' => false,
                'message' => 'Silakan tunggu 30 detik sebelum memeriksa pembayaran lagi.',
            ], 429);
        }

        Cache::put($cacheKey, true, 30);

        // Send Telegram notification to admin
        try {
            $formattedAmount = number_format($order->total_amount, 0, ',', '.');
            $customer = $order->email_or_whatsapp ?: ($user->email ?: $user->phone);
            $message = "👀 *Pengecekan Status Pembayaran*\n\n"
                     . "📦 *Order ID:* `{$order->id}`\n"
                     . "👤 *Pelanggan:* {$customer}\n"
                     . "💰 *Nominal:* Rp {$formattedAmount}\n\n"
                     . "Pelanggan sedang mengecek status pembayaran di halaman katalog.";
            $this->telegramService->sendMessage(
                env('TELEGRAM_ADMIN_ID') ?: config('services.telegram.admin_id', '6515967618'),
                $message
            );
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error("CatalogController: Gagal mengirim notifikasi check-payment ke Telegram: " . $e->getMessage());
        }

        return response()->json($order->toProgressPayload());
    }
}
