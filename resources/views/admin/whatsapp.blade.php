@extends('layouts.app', ['title' => 'Manajemen Bot WhatsApp'])

@section('content')
<div class="space-y-6 sm:space-y-8 max-w-6xl">
    
    <!-- Header -->
    <div class="border-b border-slate-200 dark:border-slate-800 pb-5">
        <p class="text-sm text-slate-550 dark:text-slate-400">Hubungkan nomor WhatsApp khusus Anda dan atur alur OTP & notifikasi toko.</p>
    </div>

    @if(session('success'))
        <div class="p-4 bg-emerald-50 dark:bg-emerald-955/20 border border-emerald-250 text-emerald-600 rounded-2xl text-xs font-bold shadow-xs">
            🎉 {{ session('success') }}
        </div>
    @endif

    @if(session('error'))
        <div class="p-4 bg-red-50 dark:bg-red-955/20 border border-red-200/30 text-red-600 rounded-2xl text-xs font-bold shadow-xs">
            ❌ {{ session('error') }}
        </div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 sm:gap-8">
        
        <!-- Status & QR Code (Left Column) -->
        <div class="lg:col-span-1 space-y-6">
            <div class="bg-white dark:bg-slate-900 border border-slate-100 dark:border-slate-800 rounded-3xl p-6 shadow-sm flex flex-col items-center justify-center text-center relative overflow-hidden">
                <!-- Header Icon -->
                <div class="w-14 h-14 bg-emerald-500/10 text-emerald-500 rounded-full flex items-center justify-center mb-4">
                    <svg class="w-7 h-7" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M8.625 12a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0H8.25m4.125 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0H12m4.125 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0h-.375M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"></path></svg>
                </div>
                
                <h4 class="font-extrabold text-sm text-slate-850 dark:text-slate-100">Status Koneksi</h4>
                
                <!-- Status Badges -->
                <div class="mt-2.5 mb-6" id="status-badge-container">
                    <span class="inline-flex items-center px-3 py-1 rounded-full text-[10px] font-extrabold uppercase bg-slate-100 dark:bg-slate-800 text-slate-500 dark:text-slate-400">
                        🔄 Mengecek...
                    </span>
                </div>

                <!-- QR Code Container -->
                <div id="qr-container" class="hidden flex flex-col items-center justify-center p-4 bg-slate-50 dark:bg-slate-950/40 rounded-2xl border border-slate-100 dark:border-slate-900 w-full">
                    <canvas id="qr-canvas" class="max-w-full rounded shadow-sm bg-white p-2"></canvas>
                    <p class="text-[10px] text-slate-500 dark:text-slate-400 mt-3 font-bold">Pindai QR Code ini menggunakan menu Perangkat Tertaut pada aplikasi WhatsApp Anda.</p>
                </div>

                <!-- Ready Container -->
                <div id="ready-container" class="hidden py-4 text-emerald-600 dark:text-emerald-400 font-extrabold text-xs">
                    🟢 WhatsApp Terhubung & Siap Digunakan!
                </div>

                <!-- Disconnect Button -->
                <div id="disconnect-container" class="hidden mt-6 w-full pt-4 border-t border-slate-100 dark:border-slate-800">
                    <form action="{{ route('admin.whatsapp.disconnect') }}" method="POST" onsubmit="return confirm('Apakah Anda yakin ingin mengeluarkan sesi bot WhatsApp ini?');">
                        @csrf
                        <button type="submit" class="w-full py-3 bg-red-50 hover:bg-red-100 text-red-650 font-bold rounded-2xl text-xs transition duration-150">
                            🚪 Putuskan Perangkat
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <!-- Settings Form & Testing (Right Column) -->
        <div class="lg:col-span-2 space-y-6 sm:space-y-8">
            <!-- Configuration Card -->
            <div class="bg-white dark:bg-slate-900 border border-slate-100 dark:border-slate-800 rounded-3xl p-6 sm:p-8 shadow-sm">
                <h4 class="font-extrabold text-sm text-slate-850 dark:text-slate-100 mb-5 border-b border-slate-100 dark:border-slate-850 pb-3 flex items-center space-x-2">
                    <span>⚙️</span> <span>Konfigurasi Bot WhatsApp</span>
                </h4>

                <form action="{{ route('admin.whatsapp.settings') }}" method="POST" class="space-y-5">
                    @csrf

                    <!-- Enabled Toggle -->
                    <div class="space-y-1.5">
                        <label for="whatsapp_bot_enabled" class="block text-xs font-bold text-slate-550 dark:text-slate-400 uppercase tracking-wider">Aktifkan Bot WhatsApp</label>
                        <select id="whatsapp_bot_enabled" name="whatsapp_bot_enabled" class="w-full px-4 py-3 bg-slate-50 dark:bg-slate-950/20 border border-slate-200 dark:border-slate-800 focus:border-blue-500 focus:bg-white focus:outline-none rounded-2xl text-sm font-semibold transition-all duration-200">
                            <option value="1" {{ $botEnabled === '1' ? 'selected' : '' }}>✅ Aktif</option>
                            <option value="0" {{ $botEnabled === '0' ? 'selected' : '' }}>❌ Nonaktif</option>
                        </select>
                    </div>

                    <!-- OTP Enabled Toggle -->
                    <div class="space-y-1.5">
                        <label for="whatsapp_bot_otp_enabled" class="block text-xs font-bold text-slate-550 dark:text-slate-400 uppercase tracking-wider">Aktifkan Verifikasi OTP Registrasi</label>
                        <select id="whatsapp_bot_otp_enabled" name="whatsapp_bot_otp_enabled" class="w-full px-4 py-3 bg-slate-50 dark:bg-slate-950/20 border border-slate-200 dark:border-slate-800 focus:border-blue-500 focus:bg-white focus:outline-none rounded-2xl text-sm font-semibold transition-all duration-200">
                            <option value="1" {{ $otpEnabled === '1' ? 'selected' : '' }}>✅ Aktif</option>
                            <option value="0" {{ $otpEnabled === '0' ? 'selected' : '' }}>❌ Nonaktif (Gunakan Persetujuan Manual Admin)</option>
                        </select>
                    </div>

                    <!-- Group ID / JID -->
                    <div class="space-y-1.5">
                        <div class="flex items-center justify-between">
                            <label for="whatsapp_bot_group_id" class="block text-xs font-bold text-slate-550 dark:text-slate-400 uppercase tracking-wider">ID Grup WhatsApp (Tujuan Broadcast)</label>
                            <button type="button" onclick="loadWhatsAppGroups()" class="text-[11px] font-bold text-blue-600 hover:text-blue-700 dark:text-blue-400 hover:underline flex items-center space-x-1">
                                <span>🔍</span> <span>Pilih dari Grup Terdaftar</span>
                            </button>
                        </div>
                        <input type="text" id="whatsapp_bot_group_id" name="whatsapp_bot_group_id" value="{{ $groupId }}" placeholder="Contoh: 120363025555555555@g.us atau ID grup Anda" class="w-full px-4 py-3 bg-slate-50 dark:bg-slate-950/20 border border-slate-200 dark:border-slate-800 focus:border-blue-500 focus:bg-white focus:outline-none rounded-2xl text-sm font-semibold transition-all duration-200">
                        <div id="group-select-container" class="hidden mt-2 p-3 bg-slate-100 dark:bg-slate-950/50 rounded-2xl border border-slate-200 dark:border-slate-800 space-y-2">
                            <span class="text-xs font-bold text-slate-700 dark:text-slate-300">Pilih Grup:</span>
                            <select id="group_select_dropdown" onchange="selectGroupFromDropdown(this)" class="w-full px-3 py-2 bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl text-xs font-semibold focus:outline-none">
                                <option value="">-- Memuat grup... --</option>
                            </select>
                        </div>
                        <p class="text-[10px] text-slate-450 dark:text-slate-500 font-medium">Gunakan ID grup lengkap berakhiran <code>@g.us</code>. Bot akan mem-broadcast update dan status ke grup ini.</p>
                    </div>

                    <!-- Admin Private Phone (Notifikasi Status OKEConnect) -->
                    <div class="space-y-1.5">
                        <label for="whatsapp_bot_admin_phone" class="block text-xs font-bold text-slate-550 dark:text-slate-400 uppercase tracking-wider">Nomor WhatsApp Pribadi Admin</label>
                        <input type="text" id="whatsapp_bot_admin_phone" name="whatsapp_bot_admin_phone" value="{{ $adminPhone }}" placeholder="Contoh: 08123456789 atau 628123456789" class="w-full px-4 py-3 bg-slate-50 dark:bg-slate-950/20 border border-slate-200 dark:border-slate-800 focus:border-blue-500 focus:bg-white focus:outline-none rounded-2xl text-sm font-semibold transition-all duration-200">
                        <div class="flex items-center justify-between pt-1">
                            <p class="text-[10px] text-slate-450 dark:text-slate-500 font-medium">Nomor WA Anda untuk menerima notifikasi otomatis ketika ada perubahan status produk OKEConnect (Open ↔ Close).</p>
                            <button type="button" id="btn-check-stock-admin" onclick="checkStockToAdminWa()" class="text-[11px] font-bold text-emerald-600 hover:text-emerald-700 dark:text-emerald-400 hover:underline flex items-center space-x-1 whitespace-nowrap ml-2">
                                <span>📲</span> <span>Kirim Cek Stok ke WA Saya</span>
                            </button>
                        </div>
                        <div id="check-stock-result" class="hidden p-2.5 rounded-xl text-xs font-bold mt-2"></div>
                    </div>

                    <!-- API URL Gateway -->
                    <div class="space-y-1.5">
                        <label for="whatsapp_bot_api_url" class="block text-xs font-bold text-slate-550 dark:text-slate-400 uppercase tracking-wider">URL API Gateway Lokal (Port 3000)</label>
                        <input type="url" id="whatsapp_bot_api_url" name="whatsapp_bot_api_url" value="{{ $apiUrl }}" placeholder="http://127.0.0.1:3000" class="w-full px-4 py-3 bg-slate-50 dark:bg-slate-950/20 border border-slate-200 dark:border-slate-800 focus:border-blue-500 focus:bg-white focus:outline-none rounded-2xl text-sm font-semibold transition-all duration-200" required>
                    </div>

                    <!-- Save Button -->
                    <div class="pt-4 border-t border-slate-100 dark:border-slate-800 flex justify-end">
                        <button type="submit" class="px-6 py-3.5 bg-blue-600 hover:bg-blue-700 text-white rounded-2xl text-xs font-extrabold shadow-lg shadow-blue-500/20 active:scale-95 transition-all duration-200">
                            💾 Simpan Konfigurasi
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Daftar Pesan Otomatis & Tujuan Pengiriman -->
    <div class="bg-white dark:bg-slate-900 border border-slate-100 dark:border-slate-800 rounded-3xl p-6 sm:p-8 shadow-sm">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-slate-100 dark:border-slate-800 pb-4 mb-5">
            <div>
                <h4 class="font-extrabold text-sm text-slate-850 dark:text-slate-100 flex items-center space-x-2">
                    <span>🤖</span> <span>Daftar Pesan Otomatis & Tujuan Pengiriman</span>
                </h4>
                <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">
                    Daftar seluruh template pesan yang telah dibuat dan dikirim otomatis pada kondisi tertentu. Pilih tujuan pengiriman di samping setiap pesan:
                </p>
            </div>
            <div class="flex flex-wrap gap-2 text-[11px]">
                <span class="inline-flex items-center px-2.5 py-1 rounded-full font-bold bg-blue-50 dark:bg-blue-950/30 text-blue-700 dark:text-blue-400 border border-blue-200 dark:border-blue-900">
                    👤 WA Admin: {{ $adminPhone ?: 'Belum diisi' }}
                </span>
                <span class="inline-flex items-center px-2.5 py-1 rounded-full font-bold bg-emerald-50 dark:bg-emerald-950/30 text-emerald-700 dark:text-emerald-400 border border-emerald-200 dark:border-emerald-900">
                    👥 Grup: {{ $groupId ?: 'Belum diisi' }}
                </span>
            </div>
        </div>

        <form action="{{ route('admin.whatsapp.auto_messages') }}" method="POST" class="space-y-4">
            @csrf

            <div class="divide-y divide-slate-100 dark:divide-slate-800 border border-slate-100 dark:border-slate-800 rounded-2xl overflow-hidden">
                @foreach($autoMessages as $item)
                    @php
                        $isAdminChecked = $autoMessageSettings[$item['key']]['admin'] ?? false;
                        $isGroupChecked = $autoMessageSettings[$item['key']]['group'] ?? false;
                    @endphp
                    <div class="p-4 sm:p-5 bg-white dark:bg-slate-900 hover:bg-slate-50/50 dark:hover:bg-slate-800/20 transition-all duration-150">
                        <div class="flex flex-col lg:flex-row md:items-center justify-between gap-4">
                            <!-- Left: Info Pesan & Kondisi -->
                            <div class="flex-1 space-y-1.5">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-extrabold text-sm text-slate-800 dark:text-slate-100">{{ $item['title'] }}</span>
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-blue-50 dark:bg-blue-950/40 text-blue-600 dark:text-blue-400 border border-blue-200 dark:border-blue-900">
                                        {{ $item['badge'] }}
                                    </span>
                                </div>
                                <p class="text-xs text-slate-500 dark:text-slate-400 leading-relaxed">
                                    <strong class="text-slate-600 dark:text-slate-300">Kondisi:</strong> {{ $item['trigger'] }}
                                </p>
                                <div class="pt-1">
                                    <button type="button" onclick="toggleAutoMsgPreview('{{ $item['key'] }}')" class="text-[11px] font-bold text-blue-600 dark:text-blue-400 hover:underline inline-flex items-center space-x-1">
                                        <span>👁️</span> <span id="toggle-label-{{ $item['key'] }}">Lihat Contoh Isi Pesan</span>
                                    </button>
                                </div>
                            </div>

                            <!-- Right: Checkboxes (1. WhatsApp Admin, 2. Grup yang Dipilih) -->
                            <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-3 shrink-0">
                                <label class="flex items-center space-x-2.5 px-4 py-2.5 rounded-2xl border border-slate-200 dark:border-slate-800 bg-slate-50 dark:bg-slate-950/30 hover:bg-blue-50 dark:hover:bg-blue-950/20 cursor-pointer transition-all">
                                    <input type="checkbox"
                                           name="auto_messages[{{ $item['key'] }}][admin]"
                                           value="1"
                                           {{ $isAdminChecked ? 'checked' : '' }}
                                           class="w-4 h-4 text-blue-600 rounded border-slate-300 dark:border-slate-700 focus:ring-blue-500">
                                    <span class="text-xs font-bold text-slate-700 dark:text-slate-200 whitespace-nowrap">1. WhatsApp Admin</span>
                                </label>

                                <label class="flex items-center space-x-2.5 px-4 py-2.5 rounded-2xl border border-slate-200 dark:border-slate-800 bg-slate-50 dark:bg-slate-950/30 hover:bg-emerald-50 dark:hover:bg-emerald-950/20 cursor-pointer transition-all">
                                    <input type="checkbox"
                                           name="auto_messages[{{ $item['key'] }}][group]"
                                           value="1"
                                           {{ $isGroupChecked ? 'checked' : '' }}
                                           class="w-4 h-4 text-emerald-600 rounded border-slate-300 dark:border-slate-700 focus:ring-emerald-500">
                                    <span class="text-xs font-bold text-slate-700 dark:text-slate-200 whitespace-nowrap">2. Grup yang Dipilih</span>
                                </label>
                            </div>
                        </div>

                        <!-- Collapsible Message Preview -->
                        <div id="auto-msg-preview-{{ $item['key'] }}" class="hidden mt-3 p-3.5 bg-slate-50 dark:bg-slate-950/50 border border-slate-200 dark:border-slate-800 rounded-2xl">
                            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400 dark:text-slate-500 block mb-1.5">Format Pesan Otomatis:</span>
                            <pre class="whitespace-pre-wrap font-mono text-xs text-slate-700 dark:text-slate-300 leading-relaxed">{{ $item['preview'] }}</pre>
                        </div>
                    </div>
                @endforeach
            </div>

            <div class="pt-3 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <p class="text-[11px] text-slate-450 dark:text-slate-500">
                    Pastikan <strong>Nomor WhatsApp Pribadi Admin</strong> atau <strong>ID Grup WhatsApp</strong> di atas sudah terisi dan status bot <strong>Aktif</strong>.
                </p>
                <button type="submit" class="px-6 py-3.5 bg-blue-600 hover:bg-blue-700 text-white rounded-2xl text-xs font-extrabold shadow-lg shadow-blue-500/20 active:scale-95 transition-all duration-200 whitespace-nowrap">
                    💾 Simpan Tujuan Pesan Otomatis
                </button>
            </div>
        </form>
    </div>

    <!-- Manual Broadcast & Testing Row -->
    <div class="grid grid-cols-1 md:grid-cols-2 gap-6 sm:gap-8">
        <!-- Broadcast ke Grup Card -->
        <div class="bg-white dark:bg-slate-900 border border-slate-100 dark:border-slate-800 rounded-3xl p-6 sm:p-8 shadow-sm">
            <h4 class="font-extrabold text-sm text-slate-850 dark:text-slate-100 mb-5 border-b border-slate-100 dark:border-slate-850 pb-3 flex items-center justify-between">
                <span class="flex items-center space-x-2">
                    <span>📢</span> <span>Broadcast Pesan ke Grup WhatsApp</span>
                </span>
                <span class="text-[11px] font-bold text-slate-400 dark:text-slate-500 font-mono">
                    {{ $groupId ?: 'Grup belum disimpan' }}
                </span>
            </h4>

            <div class="space-y-4">
                <div class="space-y-1.5">
                    <label for="broadcast_message" class="block text-xs font-bold text-slate-550 dark:text-slate-400 uppercase tracking-wider">Isi Pesan Broadcast</label>
                    <textarea id="broadcast_message" rows="4" placeholder="Ketik pesan informasi, promo, atau pengumuman yang ingin dikirim ke grup WhatsApp..." class="w-full px-4 py-3 bg-slate-50 dark:bg-slate-950/20 border border-slate-200 dark:border-slate-800 focus:border-blue-500 focus:bg-white focus:outline-none rounded-2xl text-sm font-medium transition-all duration-200 leading-relaxed"></textarea>
                    <p class="text-[11px] text-slate-450 dark:text-slate-500 font-medium">Mendukung format teks WhatsApp: *tebal*, _miring_, ~coret~, dan baris baru.</p>
                </div>

                <div class="flex items-center justify-between pt-2">
                    <div class="text-xs text-slate-500 dark:text-slate-400">
                        Target: <strong class="text-blue-600 dark:text-blue-400 font-semibold">{{ $groupId ?: 'Grup belum diatur' }}</strong>
                    </div>
                    <button type="button" id="btn-broadcast-group" onclick="sendBroadcastGroup()" class="px-6 py-3.5 bg-blue-600 hover:bg-blue-700 text-white font-extrabold rounded-2xl text-xs transition duration-200 shadow-md shadow-blue-500/20 active:scale-95 flex items-center space-x-2">
                        <span>📢</span> <span>Kirim Broadcast Sekarang</span>
                    </button>
                </div>
                <div id="broadcast-result" class="hidden p-3.5 rounded-xl text-xs font-bold"></div>
            </div>
        </div>

        <!-- Testing Card -->
        <div class="bg-white dark:bg-slate-900 border border-slate-100 dark:border-slate-800 rounded-3xl p-6 sm:p-8 shadow-sm">
            <h4 class="font-extrabold text-sm text-slate-850 dark:text-slate-100 mb-5 border-b border-slate-100 dark:border-slate-850 pb-3 flex items-center space-x-2">
                <span>✉️</span> <span>Uji Coba Kirim Pesan Personal</span>
            </h4>

            <div class="space-y-4">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div class="space-y-1.5">
                        <label for="test_phone" class="block text-xs font-bold text-slate-550 dark:text-slate-400 uppercase tracking-wider">Nomor WA Tujuan</label>
                        <input type="text" id="test_phone" placeholder="Contoh: 08123456789" class="w-full px-4 py-3 bg-slate-50 dark:bg-slate-950/20 border border-slate-200 dark:border-slate-800 focus:border-blue-500 focus:bg-white focus:outline-none rounded-2xl text-sm font-semibold transition-all duration-200">
                    </div>
                    <div class="space-y-1.5">
                        <label for="test_message" class="block text-xs font-bold text-slate-550 dark:text-slate-400 uppercase tracking-wider">Isi Pesan</label>
                        <input type="text" id="test_message" placeholder="Halo! Ini pesan tes." class="w-full px-4 py-3 bg-slate-50 dark:bg-slate-950/20 border border-slate-200 dark:border-slate-800 focus:border-blue-500 focus:bg-white focus:outline-none rounded-2xl text-sm font-semibold transition-all duration-200">
                    </div>
                </div>
                <div class="flex justify-end">
                    <button type="button" onclick="sendTestMessage()" class="px-5 py-3 bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold rounded-2xl text-xs transition duration-200 shadow-md shadow-emerald-500/10">
                        🚀 Kirim Pesan Uji Coba
                    </button>
                </div>
                <div id="test-result" class="hidden p-3 rounded-xl text-xs font-bold"></div>
            </div>
        </div>
    </div>
</div>

<!-- Load QRCode rendering helper -->
<script src="https://cdn.jsdelivr.net/npm/qrcode@1.4.4/build/qrcode.min.js"></script>
<script>
    const qrContainer = document.getElementById('qr-container');
    const readyContainer = document.getElementById('ready-container');
    const disconnectContainer = document.getElementById('disconnect-container');
    const badgeContainer = document.getElementById('status-badge-container');
    const qrCanvas = document.getElementById('qr-canvas');

    let currentStatus = @json($status ?? 'offline');
    let pollTimer = null;

    function applyStatusUI(data) {
        let badgeHTML = '';
        
        if (data.status === 'ready') {
            badgeHTML = `<span class="inline-flex items-center px-3 py-1 rounded-full text-[10px] font-extrabold uppercase bg-emerald-100 dark:bg-emerald-950/30 text-emerald-700 dark:text-emerald-400">🟢 Terhubung</span>`;
            qrContainer.classList.add('hidden');
            readyContainer.classList.remove('hidden');
            disconnectContainer.classList.remove('hidden');
        } else if (data.status === 'qr' && data.qr) {
            badgeHTML = `<span class="inline-flex items-center px-3 py-1 rounded-full text-[10px] font-extrabold uppercase bg-yellow-100 dark:bg-yellow-950/30 text-yellow-700 dark:text-yellow-400">🟡 Perlu Scan</span>`;
            readyContainer.classList.add('hidden');
            disconnectContainer.classList.add('hidden');
            qrContainer.classList.remove('hidden');
            
            // Render QR Code to Canvas
            if (typeof QRCode !== 'undefined') {
                QRCode.toCanvas(qrCanvas, data.qr, { width: 200, margin: 1 }, function (error) {
                    if (error) console.error(error);
                });
            }
        } else if (data.status === 'offline') {
            badgeHTML = `<span class="inline-flex items-center px-3 py-1 rounded-full text-[10px] font-extrabold uppercase bg-red-100 dark:bg-red-950/30 text-red-700 dark:text-red-400">🔴 Gateway Offline</span>`;
            qrContainer.classList.add('hidden');
            readyContainer.classList.add('hidden');
            disconnectContainer.classList.add('hidden');
        } else {
            badgeHTML = `<span class="inline-flex items-center px-3 py-1 rounded-full text-[10px] font-extrabold uppercase bg-blue-100 dark:bg-blue-950/30 text-blue-700 dark:text-blue-400">🔵 Menghubungkan...</span>`;
            qrContainer.classList.add('hidden');
            readyContainer.classList.add('hidden');
            disconnectContainer.classList.add('hidden');
        }
        
        badgeContainer.innerHTML = badgeHTML;
        currentStatus = data.status;
    }

    function scheduleNextCheck() {
        if (pollTimer) clearTimeout(pollTimer);
        if (document.hidden) return;
        // Saat sudah terhubung, periksa lebih jarang (30 dtk); saat menunggu scan QR/offline, periksa tiap 5 dtk
        const delayMs = currentStatus === 'ready' ? 30000 : 5000;
        pollTimer = setTimeout(checkStatus, delayMs);
    }

    function checkStatus() {
        if (document.hidden) return;
        fetch('{{ route("admin.whatsapp.status_ajax") }}')
            .then(res => res.json())
            .then(data => {
                applyStatusUI(data);
                scheduleNextCheck();
            })
            .catch(() => {
                badgeContainer.innerHTML = `<span class="inline-flex items-center px-3 py-1 rounded-full text-[10px] font-extrabold uppercase bg-red-100 dark:bg-red-950/30 text-red-700 dark:text-red-400">🔴 Server Offline</span>`;
                qrContainer.classList.add('hidden');
                readyContainer.classList.add('hidden');
                disconnectContainer.classList.add('hidden');
                currentStatus = 'offline';
                scheduleNextCheck();
            });
    }

    // Terapkan status awal langsung dari server tanpa request AJAX tambahan saat load
    applyStatusUI({ status: @json($status ?? 'offline'), qr: @json($qr ?? null) });
    scheduleNextCheck();

    // Hentikan polling saat tab tidak aktif, lanjutkan saat tab kembali dibuka
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            if (pollTimer) clearTimeout(pollTimer);
        } else {
            checkStatus();
        }
    });

    function loadWhatsAppGroups() {
        const container = document.getElementById('group-select-container');
        const dropdown = document.getElementById('group_select_dropdown');
        container.classList.remove('hidden');
        dropdown.innerHTML = '<option value="">⏳ Mengambil daftar grup WhatsApp...</option>';

        fetch('{{ route("admin.whatsapp.groups_ajax") }}')
            .then(res => res.json())
            .then(data => {
                if (data.success && data.groups && data.groups.length > 0) {
                    let html = '<option value="">-- Pilih Grup Anda --</option>';
                    data.groups.forEach(g => {
                        html += `<option value="${g.id}">${g.subject} (${g.id})</option>`;
                    });
                    dropdown.innerHTML = html;
                } else {
                    dropdown.innerHTML = '<option value="">❌ Tidak ada grup ditemukan. Pastikan nomor bot sudah diundang/masuk ke grup.</option>';
                }
            })
            .catch(() => {
                dropdown.innerHTML = '<option value="">❌ Gagal memuat grup dari gateway.</option>';
            });
    }

    function selectGroupFromDropdown(selectEl) {
        if (selectEl.value) {
            document.getElementById('whatsapp_bot_group_id').value = selectEl.value;
        }
    }

    function checkStockToAdminWa() {
        const btn = document.getElementById('btn-check-stock-admin');
        const resultDiv = document.getElementById('check-stock-result');
        const originalHtml = btn.innerHTML;

        btn.disabled = true;
        btn.innerHTML = '<span>⏳</span> <span>Mengirim...</span>';
        resultDiv.className = 'p-2.5 rounded-xl text-xs font-bold bg-slate-100 text-slate-700 mt-2';
        resultDiv.textContent = 'Memeriksa stok OKEConnect dan mengirim ke nomor WhatsApp Anda...';
        resultDiv.classList.remove('hidden');

        fetch('{{ route("admin.whatsapp.check_stock_admin") }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content')
            }
        })
        .then(res => res.json())
        .then(data => {
            btn.disabled = false;
            btn.innerHTML = originalHtml;

            if (data.success) {
                resultDiv.className = 'p-2.5 rounded-xl text-xs font-bold bg-emerald-50 text-emerald-700 border border-emerald-200 mt-2';
                resultDiv.textContent = '🚀 ' + data.message;
            } else {
                resultDiv.className = 'p-2.5 rounded-xl text-xs font-bold bg-red-50 text-red-700 border border-red-200 mt-2';
                resultDiv.textContent = '❌ ' + (data.message || 'Gagal mengirim laporan stok.');
            }
        })
        .catch(() => {
            btn.disabled = false;
            btn.innerHTML = originalHtml;
            resultDiv.className = 'p-2.5 rounded-xl text-xs font-bold bg-red-50 text-red-700 border border-red-200 mt-2';
            resultDiv.textContent = '❌ Terjadi kesalahan jaringan saat memproses permintaan.';
        });
    }

    function sendBroadcastGroup() {
        const messageInput = document.getElementById('broadcast_message');
        const message = messageInput.value.trim();
        const groupId = document.getElementById('whatsapp_bot_group_id').value.trim();
        const resultDiv = document.getElementById('broadcast-result');
        const btn = document.getElementById('btn-broadcast-group');

        if (!message) {
            alert('Silakan tulis isi pesan broadcast terlebih dahulu.');
            messageInput.focus();
            return;
        }

        if (!groupId) {
            alert('ID Grup belum diatur! Silakan pilih atau isi ID Grup WhatsApp di atas.');
            return;
        }

        const originalBtnHtml = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span>⏳</span> <span>Mengirim...</span>';

        resultDiv.className = 'p-3.5 rounded-xl text-xs font-bold bg-slate-100 text-slate-700';
        resultDiv.textContent = 'Sedang menyiarkan pesan ke grup WhatsApp...';
        resultDiv.classList.remove('hidden');

        fetch('{{ route("admin.whatsapp.broadcast_group") }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content')
            },
            body: JSON.stringify({ message, group_id: groupId })
        })
        .then(res => res.json())
        .then(data => {
            btn.disabled = false;
            btn.innerHTML = originalBtnHtml;

            if (data.success) {
                resultDiv.className = 'p-3.5 rounded-xl text-xs font-bold bg-emerald-50 text-emerald-700 border border-emerald-200';
                resultDiv.textContent = '🚀 Sukses! Pesan broadcast berhasil terkirim ke grup WhatsApp.';
                messageInput.value = '';
            } else {
                resultDiv.className = 'p-3.5 rounded-xl text-xs font-bold bg-red-50 text-red-700 border border-red-200';
                resultDiv.textContent = '❌ Gagal mengirim broadcast: ' + (data.error || 'Terjadi kesalahan sistem.');
            }
        })
        .catch(err => {
            btn.disabled = false;
            btn.innerHTML = originalBtnHtml;
            resultDiv.className = 'p-3.5 rounded-xl text-xs font-bold bg-red-50 text-red-700 border border-red-200';
            resultDiv.textContent = '❌ Terjadi kesalahan jaringan saat mengirim broadcast.';
        });
    }

    function sendTestMessage() {
        const phone = document.getElementById('test_phone').value;
        const message = document.getElementById('test_message').value;
        const resultDiv = document.getElementById('test-result');

        if (!phone || !message) {
            alert('Silakan lengkapi nomor WA tujuan dan isi pesan.');
            return;
        }

        resultDiv.className = 'p-3 rounded-xl text-xs font-bold bg-slate-100 text-slate-650';
        resultDiv.textContent = 'Sedang mengirim...';
        resultDiv.classList.remove('hidden');

        fetch('{{ route("admin.whatsapp.test_send") }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content')
            },
            body: JSON.stringify({ phone, message })
        })
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                resultDiv.className = 'p-3 rounded-xl text-xs font-bold bg-emerald-50 text-emerald-600 border border-emerald-200/50';
                resultDiv.textContent = '🚀 Pesan berhasil dikirim ke gateway!';
            } else {
                resultDiv.className = 'p-3 rounded-xl text-xs font-bold bg-red-50 text-red-650 border border-red-200/30';
                resultDiv.textContent = '❌ Gagal mengirim: ' + (data.error || 'Gateway offline');
            }
        })
        .catch(err => {
            resultDiv.className = 'p-3 rounded-xl text-xs font-bold bg-red-50 text-red-650 border border-red-200/30';
            resultDiv.textContent = '❌ Terjadi kesalahan jaringan. Pastikan API gateway sudah dinyalakan.';
        });
    }

    function toggleAutoMsgPreview(key) {
        const preview = document.getElementById('auto-msg-preview-' + key);
        const label = document.getElementById('toggle-label-' + key);
        if (!preview) return;

        const isHidden = preview.classList.toggle('hidden');
        if (label) {
            label.textContent = isHidden ? 'Lihat Contoh Isi Pesan' : 'Sembunyikan Isi Pesan';
        }
    }
</script>
@endsection
