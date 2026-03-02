<?php

namespace App\Services;

use App\Models\Barang;
use App\Models\BarangKeluar;
use App\Models\BarangMasuk;
use App\Models\TelegramUser;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class TelegramBotService
{
    protected string $token;
    protected string $apiUrl;

    public function __construct()
    {
        $this->token  = config('telegram.bot_token');
        $this->apiUrl = "https://api.telegram.org/bot{$this->token}";
    }

    // ─── KIRIM PESAN ────────────────────────────────────────────────────────────

    public function sendMessage(int|string $chatId, string $text, array $extra = []): array
    {
        $payload = array_merge([
            'chat_id'    => $chatId,
            'text'       => $text,
            'parse_mode' => 'HTML',
        ], $extra);

        $response = Http::post("{$this->apiUrl}/sendMessage", $payload);
        return $response->json();
    }

    public function sendPhoto(int|string $chatId, string $photo, string $caption = '', array $extra = []): array
    {
        $payload = array_merge([
            'chat_id'    => $chatId,
            'photo'      => $photo,
            'caption'    => $caption,
            'parse_mode' => 'HTML',
        ], $extra);

        $response = Http::post("{$this->apiUrl}/sendPhoto", $payload);
        return $response->json();
    }

    public function editMessage(int|string $chatId, int $messageId, string $text, array $extra = []): void
    {
        Http::post("{$this->apiUrl}/editMessageText", array_merge([
            'chat_id'    => $chatId,
            'message_id' => $messageId,
            'text'       => $text,
            'parse_mode' => 'HTML',
        ], $extra));
    }

    public function answerCallbackQuery(string $callbackQueryId, string $text = ''): void
    {
        Http::post("{$this->apiUrl}/answerCallbackQuery", [
            'callback_query_id' => $callbackQueryId,
            'text'              => $text,
        ]);
    }

    public function getFile(string $fileId): ?string
    {
        $response = Http::get("{$this->apiUrl}/getFile", ['file_id' => $fileId]);
        $data     = $response->json();
        if ($data['ok'] ?? false) {
            return $data['result']['file_path'];
        }
        return null;
    }

    public function downloadAndSave(string $fileId, string $folder = 'telegram'): ?string
    {
        $filePath = $this->getFile($fileId);
        if (!$filePath) return null;

        $fileUrl  = "https://api.telegram.org/file/bot{$this->token}/{$filePath}";
        $contents = Http::get($fileUrl)->body();
        $ext      = pathinfo($filePath, PATHINFO_EXTENSION);
        $name     = $folder . '/' . uniqid() . '.' . $ext;

        Storage::disk('public')->put($name, $contents);
        return $name;
    }

    // ─── KEYBOARD HELPERS ───────────────────────────────────────────────────────

    public function inlineKeyboard(array $buttons): array
    {
        return ['reply_markup' => json_encode(['inline_keyboard' => $buttons])];
    }

    public function replyKeyboard(array $buttons, bool $resize = true): array
    {
        return ['reply_markup' => json_encode([
            'keyboard'          => $buttons,
            'resize_keyboard'   => $resize,
            'one_time_keyboard' => false,
        ])];
    }

    public function removeKeyboard(): array
    {
        return ['reply_markup' => json_encode(['remove_keyboard' => true])];
    }

    public function mainMenuKeyboard(): array
    {
        return $this->replyKeyboard([
            [['text' => '📥 Barang Masuk'], ['text' => '📤 Barang Keluar']],
            [['text' => '📊 Cek Stok'], ['text' => '🔍 Cari Barang']],
            [['text' => '📋 Laporan Hari Ini'], ['text' => '⚠️ Stok Menipis']],
            [['text' => '📦 Daftar Barang'], ['text' => '❓ Bantuan']],
        ]);
    }

    public function adminMenuKeyboard(): array
    {
        return $this->replyKeyboard([
            [['text' => '📥 Barang Masuk'], ['text' => '📤 Barang Keluar']],
            [['text' => '📊 Cek Stok'], ['text' => '🔍 Cari Barang']],
            [['text' => '📋 Laporan Hari Ini'], ['text' => '⚠️ Stok Menipis']],
            [['text' => '📦 Daftar Barang'], ['text' => '➕ Tambah Barang']],
            [['text' => '👥 Kelola User'], ['text' => '❓ Bantuan']],
        ]);
    }

    // ─── PROSES UPDATE UTAMA ────────────────────────────────────────────────────

    public function handleUpdate(array $update): void
    {
        try {
            if (isset($update['callback_query'])) {
                $this->handleCallbackQuery($update['callback_query']);
                return;
            }

            if (!isset($update['message'])) return;

            $message = $update['message'];
            $chatId  = $message['chat']['id'];
            $from    = $message['from'];

            $telegramUser = $this->getOrCreateUser($from);

            if (!$telegramUser->is_active) {
                $this->sendMessage($chatId, '⛔ Akun Anda dinonaktifkan. Hubungi admin.');
                return;
            }

            $telegramUser->update(['last_active_at' => now()]);

            // Cek apakah dalam sesi multi-step
            if ($telegramUser->session_state) {
                $this->handleSessionState($message, $telegramUser);
                return;
            }

            // Proses perintah / teks
            if (isset($message['text'])) {
                $this->handleTextMessage($message, $telegramUser);
            } elseif (isset($message['photo'])) {
                $this->handlePhotoMessage($message, $telegramUser);
            }
        } catch (\Exception $e) {
            Log::error('Telegram Bot Error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
        }
    }

    protected function getOrCreateUser(array $from): TelegramUser
    {
        return TelegramUser::updateOrCreate(
            ['telegram_id' => $from['id']],
            [
                'username'   => $from['username'] ?? null,
                'first_name' => $from['first_name'] ?? null,
                'last_name'  => $from['last_name'] ?? null,
            ]
        );
    }

    // ─── HANDLE TEKS ────────────────────────────────────────────────────────────

    protected function handleTextMessage(array $message, TelegramUser $user): void
    {
        $chatId = $message['chat']['id'];
        $text   = trim($message['text']);

        match (true) {
            $text === '/start'                => $this->cmdStart($chatId, $user),
            $text === '/menu'                 => $this->cmdMenu($chatId, $user),
            $text === '📥 Barang Masuk'       => $this->cmdBarangMasuk($chatId, $user),
            $text === '📤 Barang Keluar'      => $this->cmdBarangKeluar($chatId, $user),
            $text === '📊 Cek Stok'           => $this->cmdCekStok($chatId),
            $text === '🔍 Cari Barang'        => $this->cmdCariBarang($chatId, $user),
            $text === '📋 Laporan Hari Ini'   => $this->cmdLaporanHariIni($chatId),
            $text === '⚠️ Stok Menipis'       => $this->cmdStokMenipis($chatId),
            $text === '📦 Daftar Barang'      => $this->cmdDaftarBarang($chatId),
            $text === '➕ Tambah Barang'       => $this->cmdTambahBarang($chatId, $user),
            $text === '👥 Kelola User'        => $this->cmdKelolaUser($chatId, $user),
            $text === '❓ Bantuan'            => $this->cmdBantuan($chatId, $user),
            str_starts_with($text, '/stok')  => $this->cmdStokByKode($chatId, $text),
            str_starts_with($text, '/cari')  => $this->cmdCariByText($chatId, $text),
            default => $this->sendMessage($chatId, '❓ Perintah tidak dikenal. Ketik <b>❓ Bantuan</b> atau /menu untuk melihat menu.'),
        };
    }

    // ─── HANDLE FOTO ────────────────────────────────────────────────────────────

    protected function handlePhotoMessage(array $message, TelegramUser $user): void
    {
        $chatId = $message['chat']['id'];
        if ($user->session_state) {
            $this->handleSessionState($message, $user);
        } else {
            $this->sendMessage($chatId, 'ℹ️ Silakan mulai transaksi terlebih dahulu dengan memilih menu.');
        }
    }

    // ─── HANDLE SESI ────────────────────────────────────────────────────────────

    protected function handleSessionState(array $message, TelegramUser $user): void
    {
        $chatId = $message['chat']['id'];
        $state  = $user->session_state;
        $data   = $user->session_data ?? [];
        $text   = $message['text'] ?? null;

        if ($text === '/batal' || $text === 'Batal ❌') {
            $user->clearSession();
            $keyboard = $user->isAdmin() ? $this->adminMenuKeyboard() : $this->mainMenuKeyboard();
            $this->sendMessage($chatId, '❌ Transaksi dibatalkan.', $keyboard);
            return;
        }

        // Route berdasarkan state
        if (str_starts_with($state, 'masuk_')) {
            $this->handleMasukSession($message, $user, $state, $data);
        } elseif (str_starts_with($state, 'keluar_')) {
            $this->handleKeluarSession($message, $user, $state, $data);
        } elseif (str_starts_with($state, 'cari_')) {
            $this->handleCariSession($message, $user, $state, $data);
        } elseif (str_starts_with($state, 'tambah_barang_')) {
            $this->handleTambahBarangSession($message, $user, $state, $data);
        }
    }

    // ─── BARANG MASUK SESSION ────────────────────────────────────────────────────

    protected function handleMasukSession(array $message, TelegramUser $user, string $state, array $data): void
    {
        $chatId = $message['chat']['id'];
        $text   = $message['text'] ?? null;

        switch ($state) {
            case 'masuk_kode_barang':
                $barang = $this->findBarang($text);
                if (!$barang) {
                    $this->sendMessage($chatId, "❌ Barang dengan kode/nama <b>{$text}</b> tidak ditemukan.\nCoba lagi atau ketik /batal");
                    return;
                }
                $user->setSession('masuk_quantity', array_merge($data, ['barang_id' => $barang->id, 'nama_barang' => $barang->nama_barang, 'kode' => $barang->kode_barang]));
                $this->sendMessage($chatId,
                    "✅ Barang ditemukan: <b>{$barang->nama_barang}</b>\n" .
                    "📦 Stok saat ini: <b>{$barang->stok} {$barang->satuan}</b>\n\n" .
                    "Masukkan <b>jumlah/quantity</b> yang masuk:",
                    $this->replyKeyboard([[['text' => 'Batal ❌']]])
                );
                break;

            case 'masuk_quantity':
                if (!is_numeric($text) || (int)$text <= 0) {
                    $this->sendMessage($chatId, '❌ Masukkan angka yang valid (lebih dari 0).');
                    return;
                }
                $user->setSession('masuk_supplier', array_merge($data, ['quantity' => (int)$text]));
                $this->sendMessage($chatId, "📦 Quantity: <b>{$text}</b>\n\nMasukkan <b>nama supplier/pemasok</b>:\n(ketik <code>-</code> jika tidak ada)");
                break;

            case 'masuk_supplier':
                $user->setSession('masuk_harga', array_merge($data, ['supplier' => $text === '-' ? null : $text]));
                $this->sendMessage($chatId, "Masukkan <b>harga satuan</b> (Rp):\n(ketik <code>0</code> jika tidak ada harga)");
                break;

            case 'masuk_harga':
                $harga = (float) str_replace(['.', ',', 'Rp', ' '], ['', '.', '', ''], $text);
                $user->setSession('masuk_no_surat', array_merge($data, ['harga_satuan' => $harga]));
                $this->sendMessage($chatId, "Masukkan <b>nomor surat jalan</b>:\n(ketik <code>-</code> jika tidak ada)");
                break;

            case 'masuk_no_surat':
                $user->setSession('masuk_keterangan', array_merge($data, ['no_surat_jalan' => $text === '-' ? null : $text]));
                $this->sendMessage($chatId, "Masukkan <b>keterangan tambahan</b>:\n(ketik <code>-</code> jika tidak ada)");
                break;

            case 'masuk_keterangan':
                $user->setSession('masuk_foto', array_merge($data, ['keterangan' => $text === '-' ? null : $text]));
                $this->sendMessage($chatId,
                    "📸 Kirim <b>foto struk/barang</b> (opsional):\n(ketik <code>-</code> untuk lewati)",
                    $this->replyKeyboard([[['text' => '-']], [['text' => 'Batal ❌']]])
                );
                break;

            case 'masuk_foto':
                $fotoPath = null;
                if (isset($message['photo'])) {
                    $photos  = $message['photo'];
                    $bestPhoto = end($photos);
                    $fotoPath  = $this->downloadAndSave($bestPhoto['file_id'], 'barang_masuk');
                }
                $this->simpanBarangMasuk($chatId, $user, array_merge($data, ['foto' => $fotoPath]));
                break;
        }
    }

    protected function simpanBarangMasuk(int $chatId, TelegramUser $user, array $data): void
    {
        $barang = Barang::find($data['barang_id']);
        if (!$barang) {
            $this->sendMessage($chatId, '❌ Terjadi kesalahan. Barang tidak ditemukan.');
            $user->clearSession();
            return;
        }

        $noTransaksi = BarangMasuk::generateNoTransaksi();
        $totalHarga  = ($data['harga_satuan'] ?? 0) * $data['quantity'];

        $masuk = BarangMasuk::create([
            'no_transaksi'     => $noTransaksi,
            'barang_id'        => $barang->id,
            'telegram_user_id' => $user->id,
            'quantity'         => $data['quantity'],
            'harga_satuan'     => $data['harga_satuan'] ?? 0,
            'total_harga'      => $totalHarga,
            'supplier'         => $data['supplier'] ?? null,
            'no_surat_jalan'   => $data['no_surat_jalan'] ?? null,
            'tanggal'          => today(),
            'foto'             => $data['foto'] ?? null,
            'keterangan'       => $data['keterangan'] ?? null,
            'status'           => $user->isAdmin() ? 'verified' : 'pending',
        ]);

        // Update stok
        $stokLama = $barang->stok;
        $barang->increment('stok', $data['quantity']);
        $barang->refresh();

        $user->clearSession();
        $keyboard = $user->isAdmin() ? $this->adminMenuKeyboard() : $this->mainMenuKeyboard();

        $msg = "✅ <b>BARANG MASUK BERHASIL DICATAT!</b>\n\n";
        $msg .= "📋 No. Transaksi: <code>{$noTransaksi}</code>\n";
        $msg .= "📦 Barang: <b>{$barang->nama_barang}</b>\n";
        $msg .= "🔢 Kode: <code>{$barang->kode_barang}</code>\n";
        $msg .= "📊 Quantity: <b>+{$data['quantity']} {$barang->satuan}</b>\n";
        $msg .= "💰 Harga Satuan: <b>Rp " . number_format($data['harga_satuan'] ?? 0, 0, ',', '.') . "</b>\n";
        $msg .= "💵 Total: <b>Rp " . number_format($totalHarga, 0, ',', '.') . "</b>\n";
        $msg .= "🚚 Supplier: <b>" . ($data['supplier'] ?? '-') . "</b>\n";
        $msg .= "📝 Keterangan: " . ($data['keterangan'] ?? '-') . "\n";
        $msg .= "📅 Tanggal: <b>" . now()->format('d/m/Y H:i') . "</b>\n\n";
        $msg .= "📈 Stok: <b>{$stokLama}</b> → <b>{$barang->stok} {$barang->satuan}</b>\n";
        $msg .= "Status: " . ($user->isAdmin() ? '✅ Terverifikasi' : '⏳ Menunggu verifikasi admin');

        $this->sendMessage($chatId, $msg, $keyboard);

        // Notifikasi admin jika bukan admin
        if (!$user->isAdmin()) {
            $this->notifyAdmins("🔔 <b>Barang Masuk Baru</b>\nDari: @{$user->username}\n{$msg}");
        }
    }

    // ─── BARANG KELUAR SESSION ───────────────────────────────────────────────────

    protected function handleKeluarSession(array $message, TelegramUser $user, string $state, array $data): void
    {
        $chatId = $message['chat']['id'];
        $text   = $message['text'] ?? null;

        switch ($state) {
            case 'keluar_kode_barang':
                $barang = $this->findBarang($text);
                if (!$barang) {
                    $this->sendMessage($chatId, "❌ Barang <b>{$text}</b> tidak ditemukan. Coba lagi:");
                    return;
                }
                if ($barang->stok === 0) {
                    $this->sendMessage($chatId, "❌ Stok barang <b>{$barang->nama_barang}</b> kosong! Tidak bisa dikeluarkan.");
                    $user->clearSession();
                    return;
                }
                $user->setSession('keluar_quantity', array_merge($data, ['barang_id' => $barang->id, 'nama_barang' => $barang->nama_barang, 'stok' => $barang->stok, 'satuan' => $barang->satuan]));
                $this->sendMessage($chatId,
                    "✅ Barang: <b>{$barang->nama_barang}</b>\n📦 Stok tersedia: <b>{$barang->stok} {$barang->satuan}</b>\n\nMasukkan <b>jumlah yang dikeluarkan</b>:"
                );
                break;

            case 'keluar_quantity':
                if (!is_numeric($text) || (int)$text <= 0) {
                    $this->sendMessage($chatId, '❌ Masukkan angka valid.');
                    return;
                }
                if ((int)$text > $data['stok']) {
                    $this->sendMessage($chatId, "❌ Quantity melebihi stok! Stok tersedia: <b>{$data['stok']} {$data['satuan']}</b>");
                    return;
                }
                $user->setSession('keluar_penerima', array_merge($data, ['quantity' => (int)$text]));
                $this->sendMessage($chatId, "Masukkan <b>nama penerima</b> barang:");
                break;

            case 'keluar_penerima':
                $user->setSession('keluar_divisi', array_merge($data, ['penerima' => $text]));
                $this->sendMessage($chatId, "Masukkan <b>divisi/bagian</b> penerima:\n(ketik <code>-</code> jika tidak ada)",
                    $this->replyKeyboard([[['text' => '-']], [['text' => 'Operasional'], ['text' => 'Proyek']], [['text' => 'Maintenance'], ['text' => 'Batal ❌']]])
                );
                break;

            case 'keluar_divisi':
                $user->setSession('keluar_keperluan', array_merge($data, ['divisi_penerima' => $text === '-' ? null : $text]));
                $this->sendMessage($chatId, "Pilih <b>keperluan</b> pengeluaran barang:",
                    $this->replyKeyboard([[['text' => 'Operasional'], ['text' => 'Proyek']], [['text' => 'Maintenance'], ['text' => 'Lainnya']], [['text' => 'Batal ❌']]])
                );
                break;

            case 'keluar_keperluan':
                $keperluan = strtolower($text);
                if (!in_array($keperluan, ['operasional', 'proyek', 'maintenance', 'lainnya'])) {
                    $keperluan = 'lainnya';
                }
                $user->setSession('keluar_keterangan', array_merge($data, ['keperluan' => $keperluan]));
                $this->sendMessage($chatId, "Masukkan <b>keterangan tambahan</b>:\n(ketik <code>-</code> jika tidak ada)",
                    $this->replyKeyboard([[['text' => '-']], [['text' => 'Batal ❌']]])
                );
                break;

            case 'keluar_keterangan':
                $user->setSession('keluar_foto', array_merge($data, ['keterangan' => $text === '-' ? null : $text]));
                $this->sendMessage($chatId,
                    "📸 Kirim <b>foto bukti pengambilan</b> (opsional):\n(ketik <code>-</code> untuk lewati)",
                    $this->replyKeyboard([[['text' => '-']], [['text' => 'Batal ❌']]])
                );
                break;

            case 'keluar_foto':
                $fotoPath = null;
                if (isset($message['photo'])) {
                    $photos    = $message['photo'];
                    $bestPhoto = end($photos);
                    $fotoPath  = $this->downloadAndSave($bestPhoto['file_id'], 'barang_keluar');
                }
                $this->simpanBarangKeluar($chatId, $user, array_merge($data, ['foto' => $fotoPath]));
                break;
        }
    }

    protected function simpanBarangKeluar(int $chatId, TelegramUser $user, array $data): void
    {
        $barang = Barang::find($data['barang_id']);
        if (!$barang || $barang->stok < $data['quantity']) {
            $this->sendMessage($chatId, '❌ Stok tidak mencukupi atau barang tidak ditemukan.');
            $user->clearSession();
            return;
        }

        $noTransaksi = BarangKeluar::generateNoTransaksi();
        $harga       = $barang->harga_satuan ?? 0;
        $totalHarga  = $harga * $data['quantity'];

        BarangKeluar::create([
            'no_transaksi'     => $noTransaksi,
            'barang_id'        => $barang->id,
            'telegram_user_id' => $user->id,
            'quantity'         => $data['quantity'],
            'harga_satuan'     => $harga,
            'total_harga'      => $totalHarga,
            'penerima'         => $data['penerima'] ?? null,
            'divisi_penerima'  => $data['divisi_penerima'] ?? null,
            'tanggal'          => today(),
            'foto'             => $data['foto'] ?? null,
            'keterangan'       => $data['keterangan'] ?? null,
            'keperluan'        => $data['keperluan'] ?? 'operasional',
            'status'           => $user->isAdmin() ? 'approved' : 'pending',
        ]);

        $stokLama = $barang->stok;
        $barang->decrement('stok', $data['quantity']);
        $barang->refresh();

        $user->clearSession();
        $keyboard = $user->isAdmin() ? $this->adminMenuKeyboard() : $this->mainMenuKeyboard();

        $msg = "✅ <b>BARANG KELUAR BERHASIL DICATAT!</b>\n\n";
        $msg .= "📋 No. Transaksi: <code>{$noTransaksi}</code>\n";
        $msg .= "📦 Barang: <b>{$barang->nama_barang}</b>\n";
        $msg .= "📊 Quantity: <b>-{$data['quantity']} {$barang->satuan}</b>\n";
        $msg .= "👤 Penerima: <b>" . ($data['penerima'] ?? '-') . "</b>\n";
        $msg .= "🏢 Divisi: <b>" . ($data['divisi_penerima'] ?? '-') . "</b>\n";
        $msg .= "🎯 Keperluan: <b>" . ucfirst($data['keperluan'] ?? '-') . "</b>\n";
        $msg .= "📝 Keterangan: " . ($data['keterangan'] ?? '-') . "\n";
        $msg .= "📅 Tanggal: <b>" . now()->format('d/m/Y H:i') . "</b>\n\n";
        $msg .= "📉 Stok: <b>{$stokLama}</b> → <b>{$barang->stok} {$barang->satuan}</b>\n";

        if ($barang->isStokRendah()) {
            $msg .= "\n⚠️ <b>PERINGATAN: Stok menipis!</b> Segera lakukan pengisian.";
        }

        $this->sendMessage($chatId, $msg, $keyboard);

        if (!$user->isAdmin()) {
            $this->notifyAdmins("🔔 <b>Barang Keluar Baru</b>\nDari: @{$user->username}\n{$msg}");
        }
    }

    // ─── CARI BARANG SESSION ─────────────────────────────────────────────────────

    protected function handleCariSession(array $message, TelegramUser $user, string $state, array $data): void
    {
        $chatId = $message['chat']['id'];
        $text   = $message['text'] ?? '';

        if ($state === 'cari_keyword') {
            $user->clearSession();
            $barangs = Barang::where('nama_barang', 'like', "%{$text}%")
                ->orWhere('kode_barang', 'like', "%{$text}%")
                ->orWhere('kategori', 'like', "%{$text}%")
                ->active()->limit(10)->get();

            if ($barangs->isEmpty()) {
                $keyboard = $user->isAdmin() ? $this->adminMenuKeyboard() : $this->mainMenuKeyboard();
                $this->sendMessage($chatId, "❌ Tidak ada barang dengan kata kunci <b>{$text}</b>", $keyboard);
                return;
            }

            $msg = "🔍 <b>Hasil pencarian: \"{$text}\"</b>\n";
            $msg .= "Ditemukan <b>{$barangs->count()}</b> barang:\n\n";
            foreach ($barangs as $b) {
                $msg .= "━━━━━━━━━━━━━━━━━\n";
                $msg .= "📦 <b>{$b->nama_barang}</b>\n";
                $msg .= "🔢 Kode: <code>{$b->kode_barang}</code>\n";
                $msg .= "📊 Stok: <b>{$b->stok} {$b->satuan}</b> {$b->status_stok}\n";
                $msg .= "🏷️ Kategori: " . ($b->kategori ?? '-') . "\n";
                $msg .= "💰 Harga: Rp " . number_format($b->harga_satuan, 0, ',', '.') . "\n";
            }
            $keyboard = $user->isAdmin() ? $this->adminMenuKeyboard() : $this->mainMenuKeyboard();
            $this->sendMessage($chatId, $msg, $keyboard);
        }
    }

    // ─── TAMBAH BARANG SESSION ───────────────────────────────────────────────────

    protected function handleTambahBarangSession(array $message, TelegramUser $user, string $state, array $data): void
    {
        $chatId = $message['chat']['id'];
        $text   = $message['text'] ?? null;

        if (!$user->isAdmin()) {
            $this->sendMessage($chatId, '⛔ Hanya admin yang dapat melakukan ini.');
            $user->clearSession();
            return;
        }

        switch ($state) {
            case 'tambah_barang_nama':
                $user->setSession('tambah_barang_kategori', array_merge($data, ['nama_barang' => $text]));
                $this->sendMessage($chatId, "Masukkan <b>kategori</b> barang:\n(ketik <code>-</code> jika tidak ada)",
                    $this->replyKeyboard([[['text' => 'Elektronik'], ['text' => 'Alat Tulis']], [['text' => 'Perlengkapan'], ['text' => '-']], [['text' => 'Batal ❌']]])
                );
                break;
            case 'tambah_barang_kategori':
                $user->setSession('tambah_barang_satuan', array_merge($data, ['kategori' => $text === '-' ? null : $text]));
                $this->sendMessage($chatId, "Masukkan <b>satuan</b> barang:",
                    $this->replyKeyboard([[['text' => 'pcs'], ['text' => 'kg'], ['text' => 'liter']], [['text' => 'box'], ['text' => 'lusin'], ['text' => 'rim']], [['text' => 'Batal ❌']]])
                );
                break;
            case 'tambah_barang_satuan':
                $user->setSession('tambah_barang_stok_awal', array_merge($data, ['satuan' => $text]));
                $this->sendMessage($chatId, "Masukkan <b>stok awal</b>:", $this->replyKeyboard([[['text' => '0']], [['text' => 'Batal ❌']]]));
                break;
            case 'tambah_barang_stok_awal':
                if (!is_numeric($text) || (int)$text < 0) {
                    $this->sendMessage($chatId, '❌ Masukkan angka valid (minimal 0).');
                    return;
                }
                $user->setSession('tambah_barang_stok_min', array_merge($data, ['stok' => (int)$text]));
                $this->sendMessage($chatId, "Masukkan <b>stok minimal</b> (untuk peringatan):");
                break;
            case 'tambah_barang_stok_min':
                if (!is_numeric($text) || (int)$text < 0) {
                    $this->sendMessage($chatId, '❌ Masukkan angka valid.');
                    return;
                }
                $user->setSession('tambah_barang_harga', array_merge($data, ['stok_minimal' => (int)$text]));
                $this->sendMessage($chatId, "Masukkan <b>harga satuan</b> (Rp):\n(ketik <code>0</code> jika tidak ada)");
                break;
            case 'tambah_barang_harga':
                $harga = (float) str_replace(['.', ','], ['', '.'], $text);
                $user->setSession('tambah_barang_lokasi', array_merge($data, ['harga_satuan' => $harga]));
                $this->sendMessage($chatId, "Masukkan <b>lokasi penyimpanan</b>:\n(ketik <code>-</code> jika tidak ada)",
                    $this->replyKeyboard([[['text' => '-']], [['text' => 'Gudang A'], ['text' => 'Gudang B']], [['text' => 'Rak 1'], ['text' => 'Rak 2']], [['text' => 'Batal ❌']]])
                );
                break;
            case 'tambah_barang_lokasi':
                $user->setSession('tambah_barang_foto', array_merge($data, ['lokasi_penyimpanan' => $text === '-' ? null : $text]));
                $this->sendMessage($chatId, "📸 Kirim <b>foto barang</b> (opsional):\n(ketik <code>-</code> untuk lewati)",
                    $this->replyKeyboard([[['text' => '-']], [['text' => 'Batal ❌']]])
                );
                break;
            case 'tambah_barang_foto':
                $fotoPath = null;
                if (isset($message['photo'])) {
                    $photos    = $message['photo'];
                    $bestPhoto = end($photos);
                    $fotoPath  = $this->downloadAndSave($bestPhoto['file_id'], 'barang');
                }
                $this->simpanBarangBaru($chatId, $user, array_merge($data, ['foto' => $fotoPath]));
                break;
        }
    }

    protected function simpanBarangBaru(int $chatId, TelegramUser $user, array $data): void
    {
        $kode   = Barang::generateKode();
        $barang = Barang::create([
            'kode_barang'       => $kode,
            'nama_barang'       => $data['nama_barang'],
            'kategori'          => $data['kategori'] ?? null,
            'satuan'            => $data['satuan'] ?? 'pcs',
            'stok'              => $data['stok'] ?? 0,
            'stok_minimal'      => $data['stok_minimal'] ?? 5,
            'harga_satuan'      => $data['harga_satuan'] ?? 0,
            'lokasi_penyimpanan'=> $data['lokasi_penyimpanan'] ?? null,
            'foto'              => $data['foto'] ?? null,
        ]);

        $user->clearSession();
        $keyboard = $this->adminMenuKeyboard();

        $msg = "✅ <b>BARANG BARU BERHASIL DITAMBAHKAN!</b>\n\n";
        $msg .= "🔢 Kode: <code>{$barang->kode_barang}</code>\n";
        $msg .= "📦 Nama: <b>{$barang->nama_barang}</b>\n";
        $msg .= "🏷️ Kategori: " . ($barang->kategori ?? '-') . "\n";
        $msg .= "📏 Satuan: {$barang->satuan}\n";
        $msg .= "📊 Stok Awal: <b>{$barang->stok}</b>\n";
        $msg .= "⚠️ Stok Minimal: <b>{$barang->stok_minimal}</b>\n";
        $msg .= "💰 Harga Satuan: Rp " . number_format($barang->harga_satuan, 0, ',', '.') . "\n";
        $msg .= "📍 Lokasi: " . ($barang->lokasi_penyimpanan ?? '-');

        $this->sendMessage($chatId, $msg, $keyboard);
    }

    // ─── HANDLE CALLBACK ─────────────────────────────────────────────────────────

    protected function handleCallbackQuery(array $callbackQuery): void
    {
        $chatId   = $callbackQuery['message']['chat']['id'];
        $data     = $callbackQuery['data'];
        $msgId    = $callbackQuery['message']['message_id'];
        $callId   = $callbackQuery['id'];
        $from     = $callbackQuery['from'];

        $user = $this->getOrCreateUser($from);
        $this->answerCallbackQuery($callId);

        if (str_starts_with($data, 'stok_')) {
            $barangId = (int) str_replace('stok_', '', $data);
            $barang   = Barang::find($barangId);
            if ($barang) {
                $this->sendDetailBarang($chatId, $barang);
            }
        } elseif (str_starts_with($data, 'approve_masuk_')) {
            $id = (int) str_replace('approve_masuk_', '', $data);
            $this->approveMasuk($chatId, $id, $user, $msgId);
        } elseif (str_starts_with($data, 'approve_keluar_')) {
            $id = (int) str_replace('approve_keluar_', '', $data);
            $this->approveKeluar($chatId, $id, $user, $msgId);
        }
    }

    protected function approveMasuk(int $chatId, int $id, TelegramUser $user, int $msgId): void
    {
        if (!$user->isAdmin()) {
            $this->sendMessage($chatId, '⛔ Hanya admin yang dapat approve.');
            return;
        }
        $masuk = BarangMasuk::find($id);
        if (!$masuk || $masuk->status !== 'pending') {
            $this->sendMessage($chatId, '❌ Transaksi tidak ditemukan atau sudah diproses.');
            return;
        }
        $masuk->update(['status' => 'verified', 'verified_at' => now()]);
        $this->editMessage($chatId, $msgId, "✅ <b>Barang Masuk #{$masuk->no_transaksi}</b> telah <b>DIVERIFIKASI</b> oleh admin.");
    }

    protected function approveKeluar(int $chatId, int $id, TelegramUser $user, int $msgId): void
    {
        if (!$user->isAdmin()) {
            $this->sendMessage($chatId, '⛔ Hanya admin yang dapat approve.');
            return;
        }
        $keluar = BarangKeluar::find($id);
        if (!$keluar || $keluar->status !== 'pending') {
            $this->sendMessage($chatId, '❌ Transaksi tidak ditemukan atau sudah diproses.');
            return;
        }
        $keluar->update(['status' => 'approved', 'approved_at' => now()]);
        $this->editMessage($chatId, $msgId, "✅ <b>Barang Keluar #{$keluar->no_transaksi}</b> telah <b>DIAPPROVE</b> oleh admin.");
    }

    // ─── COMMANDS ────────────────────────────────────────────────────────────────

    protected function cmdStart(int $chatId, TelegramUser $user): void
    {
        $keyboard = $user->isAdmin() ? $this->adminMenuKeyboard() : $this->mainMenuKeyboard();
        $name     = $user->full_name ?: ('@' . $user->username);
        $role     = ucfirst($user->role);

        $msg = "🎉 <b>Selamat datang, {$name}!</b>\n\n";
        $msg .= "🤖 <b>Bot Kartu Stok Barang</b>\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━\n";
        $msg .= "👤 Role Anda: <b>{$role}</b>\n\n";
        $msg .= "Gunakan menu di bawah untuk mulai mengelola stok barang.\n\n";
        $msg .= "📥 Catat barang masuk\n";
        $msg .= "📤 Catat barang keluar\n";
        $msg .= "📊 Cek stok real-time\n";
        $msg .= "📋 Lihat laporan harian\n";

        $this->sendMessage($chatId, $msg, $keyboard);
    }

    protected function cmdMenu(int $chatId, TelegramUser $user): void
    {
        $keyboard = $user->isAdmin() ? $this->adminMenuKeyboard() : $this->mainMenuKeyboard();
        $this->sendMessage($chatId, '📋 <b>Menu Utama</b>\nPilih menu di bawah ini:', $keyboard);
    }

    protected function cmdBarangMasuk(int $chatId, TelegramUser $user): void
    {
        if (!$user->isOperator()) {
            $this->sendMessage($chatId, '⛔ Anda tidak memiliki akses untuk mencatat barang masuk.');
            return;
        }
        $user->setSession('masuk_kode_barang', []);
        $this->sendMessage($chatId,
            "📥 <b>CATAT BARANG MASUK</b>\n\nKetik /batal kapan saja untuk membatalkan.\n\nMasukkan <b>kode barang</b> atau <b>nama barang</b>:",
            $this->replyKeyboard([[['text' => 'Batal ❌']]])
        );
    }

    protected function cmdBarangKeluar(int $chatId, TelegramUser $user): void
    {
        if (!$user->isOperator()) {
            $this->sendMessage($chatId, '⛔ Anda tidak memiliki akses untuk mencatat barang keluar.');
            return;
        }
        $user->setSession('keluar_kode_barang', []);
        $this->sendMessage($chatId,
            "📤 <b>CATAT BARANG KELUAR</b>\n\nKetik /batal kapan saja untuk membatalkan.\n\nMasukkan <b>kode barang</b> atau <b>nama barang</b>:",
            $this->replyKeyboard([[['text' => 'Batal ❌']]])
        );
    }

    protected function cmdCekStok(int $chatId): void
    {
        $barangs = Barang::orderBy('nama_barang')->limit(20)->get();
        if ($barangs->isEmpty()) {
            $this->sendMessage($chatId, '📦 Belum ada barang terdaftar.');
            return;
        }

        $msg = "📊 <b>STATUS STOK BARANG</b>\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━\n";
        foreach ($barangs as $b) {
            $msg .= "{$b->status_stok} <b>{$b->nama_barang}</b>: <code>{$b->stok} {$b->satuan}</code>\n";
        }
        $msg .= "\n🟢 Aman | 🟡 Menipis | 🔴 Habis";
        $this->sendMessage($chatId, $msg);
    }

    protected function cmdCariBarang(int $chatId, TelegramUser $user): void
    {
        $user->setSession('cari_keyword', []);
        $this->sendMessage($chatId, "🔍 <b>CARI BARANG</b>\n\nMasukkan nama atau kode barang:",
            $this->replyKeyboard([[['text' => 'Batal ❌']]])
        );
    }

    protected function cmdLaporanHariIni(int $chatId): void
    {
        $masukHariIni  = BarangMasuk::whereDate('tanggal', today())->count();
        $keluarHariIni = BarangKeluar::whereDate('tanggal', today())->count();
        $totalMasuk    = BarangMasuk::whereDate('tanggal', today())->sum('total_harga');
        $totalKeluar   = BarangKeluar::whereDate('tanggal', today())->sum('total_harga');

        $topMasuk  = BarangMasuk::with('barang')->whereDate('tanggal', today())->latest()->limit(5)->get();
        $topKeluar = BarangKeluar::with('barang')->whereDate('tanggal', today())->latest()->limit(5)->get();

        $msg = "📋 <b>LAPORAN HARI INI</b>\n";
        $msg .= "📅 " . now()->format('d F Y') . "\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━\n";
        $msg .= "📥 Barang Masuk: <b>{$masukHariIni} transaksi</b>\n";
        $msg .= "    💰 Total: Rp " . number_format($totalMasuk, 0, ',', '.') . "\n";
        $msg .= "📤 Barang Keluar: <b>{$keluarHariIni} transaksi</b>\n";
        $msg .= "    💰 Total: Rp " . number_format($totalKeluar, 0, ',', '.') . "\n";

        if ($topMasuk->isNotEmpty()) {
            $msg .= "\n📥 <b>Barang Masuk Terkini:</b>\n";
            foreach ($topMasuk as $bm) {
                $msg .= "• {$bm->barang->nama_barang} (+{$bm->quantity})\n";
            }
        }
        if ($topKeluar->isNotEmpty()) {
            $msg .= "\n📤 <b>Barang Keluar Terkini:</b>\n";
            foreach ($topKeluar as $bk) {
                $msg .= "• {$bk->barang->nama_barang} (-{$bk->quantity})\n";
            }
        }

        $this->sendMessage($chatId, $msg);
    }

    protected function cmdStokMenipis(int $chatId): void
    {
        $barangs = Barang::whereColumn('stok', '<=', 'stok_minimal')->orderBy('stok')->get();

        if ($barangs->isEmpty()) {
            $this->sendMessage($chatId, '✅ Semua stok barang dalam kondisi aman!');
            return;
        }

        $msg = "⚠️ <b>BARANG DENGAN STOK MENIPIS</b>\n";
        $msg .= "Ditemukan <b>{$barangs->count()}</b> barang:\n\n";
        foreach ($barangs as $b) {
            $msg .= "━━━━━━━━━━━━━━━\n";
            $msg .= "{$b->status_stok} <b>{$b->nama_barang}</b>\n";
            $msg .= "🔢 Kode: <code>{$b->kode_barang}</code>\n";
            $msg .= "📊 Stok: <b>{$b->stok}</b> / Min: <b>{$b->stok_minimal} {$b->satuan}</b>\n";
        }

        $this->sendMessage($chatId, $msg);
    }

    protected function cmdDaftarBarang(int $chatId): void
    {
        $barangs = Barang::orderBy('nama_barang')->get();
        if ($barangs->isEmpty()) {
            $this->sendMessage($chatId, '📦 Belum ada barang terdaftar.');
            return;
        }

        $buttons = [];
        foreach ($barangs->chunk(2) as $chunk) {
            $row = [];
            foreach ($chunk as $b) {
                $row[] = ['text' => "📦 {$b->nama_barang}", 'callback_data' => "stok_{$b->id}"];
            }
            $buttons[] = $row;
        }

        $msg = "📦 <b>DAFTAR BARANG</b>\n";
        $msg .= "Total: <b>{$barangs->count()}</b> jenis barang\n\n";
        $msg .= "Pilih barang untuk melihat detail:";

        $this->sendMessage($chatId, $msg, $this->inlineKeyboard($buttons));
    }

    protected function sendDetailBarang(int $chatId, Barang $barang): void
    {
        $totalMasuk  = BarangMasuk::where('barang_id', $barang->id)->sum('quantity');
        $totalKeluar = BarangKeluar::where('barang_id', $barang->id)->sum('quantity');

        $msg = "📦 <b>DETAIL BARANG</b>\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━\n";
        $msg .= "🔢 Kode: <code>{$barang->kode_barang}</code>\n";
        $msg .= "📦 Nama: <b>{$barang->nama_barang}</b>\n";
        $msg .= "🏷️ Kategori: " . ($barang->kategori ?? '-') . "\n";
        $msg .= "📏 Satuan: {$barang->satuan}\n";
        $msg .= "📊 Stok: <b>{$barang->stok}</b> {$barang->status_stok}\n";
        $msg .= "⚠️ Stok Minimal: <b>{$barang->stok_minimal}</b>\n";
        $msg .= "💰 Harga: Rp " . number_format($barang->harga_satuan, 0, ',', '.') . "\n";
        $msg .= "📍 Lokasi: " . ($barang->lokasi_penyimpanan ?? '-') . "\n\n";
        $msg .= "📈 Total Masuk: <b>{$totalMasuk}</b>\n";
        $msg .= "📉 Total Keluar: <b>{$totalKeluar}</b>\n";

        $this->sendMessage($chatId, $msg);
    }

    protected function cmdTambahBarang(int $chatId, TelegramUser $user): void
    {
        if (!$user->isAdmin()) {
            $this->sendMessage($chatId, '⛔ Hanya admin yang dapat menambah barang baru.');
            return;
        }
        $user->setSession('tambah_barang_nama', []);
        $this->sendMessage($chatId,
            "➕ <b>TAMBAH BARANG BARU</b>\n\nKetik /batal untuk membatalkan.\n\nMasukkan <b>nama barang</b>:",
            $this->replyKeyboard([[['text' => 'Batal ❌']]])
        );
    }

    protected function cmdKelolaUser(int $chatId, TelegramUser $user): void
    {
        if (!$user->isAdmin()) {
            $this->sendMessage($chatId, '⛔ Hanya admin yang dapat mengelola user.');
            return;
        }

        $users = TelegramUser::orderBy('role')->get();
        $msg   = "👥 <b>DAFTAR USER TERDAFTAR</b>\n";
        $msg   .= "Total: <b>{$users->count()}</b> user\n\n";
        foreach ($users as $u) {
            $status = $u->is_active ? '✅' : '❌';
            $msg   .= "{$status} @{$u->username} – <b>" . ucfirst($u->role) . "</b>\n";
            $msg   .= "   ID: <code>{$u->telegram_id}</code>\n";
        }
        $msg .= "\nUntuk mengubah role, hubungi developer atau gunakan panel admin web.";
        $this->sendMessage($chatId, $msg);
    }

    protected function cmdBantuan(int $chatId, TelegramUser $user): void
    {
        $msg = "❓ <b>PANDUAN BOT STOK BARANG</b>\n\n";
        $msg .= "📥 <b>Barang Masuk</b> – Catat penerimaan barang\n";
        $msg .= "📤 <b>Barang Keluar</b> – Catat pengeluaran barang\n";
        $msg .= "📊 <b>Cek Stok</b> – Lihat semua stok barang\n";
        $msg .= "🔍 <b>Cari Barang</b> – Cari berdasarkan nama/kode\n";
        $msg .= "📋 <b>Laporan Hari Ini</b> – Ringkasan transaksi hari ini\n";
        $msg .= "⚠️ <b>Stok Menipis</b> – Barang yang perlu restok\n";
        $msg .= "📦 <b>Daftar Barang</b> – Lihat semua barang\n";
        if ($user->isAdmin()) {
            $msg .= "➕ <b>Tambah Barang</b> – Daftarkan barang baru\n";
            $msg .= "👥 <b>Kelola User</b> – Lihat daftar pengguna\n";
        }
        $msg .= "\n<b>Perintah:</b>\n";
        $msg .= "/start – Mulai bot\n";
        $msg .= "/menu – Tampilkan menu\n";
        $msg .= "/stok [kode] – Cek stok barang\n";
        $msg .= "/batal – Batalkan proses saat ini\n";
        $msg .= "\n👤 Role Anda: <b>" . ucfirst($user->role) . "</b>\n";
        $msg .= "🤖 Bot Kartu Stok Barang v1.0";

        $this->sendMessage($chatId, $msg);
    }

    protected function cmdStokByKode(int $chatId, string $text): void
    {
        $kode   = trim(str_replace('/stok', '', $text));
        if (empty($kode)) {
            $this->cmdCekStok($chatId);
            return;
        }
        $barang = Barang::where('kode_barang', $kode)->first();
        if (!$barang) {
            $this->sendMessage($chatId, "❌ Barang dengan kode <code>{$kode}</code> tidak ditemukan.");
            return;
        }
        $this->sendDetailBarang($chatId, $barang);
    }

    protected function cmdCariByText(int $chatId, string $text): void
    {
        $keyword = trim(str_replace('/cari', '', $text));
        if (empty($keyword)) {
            $this->sendMessage($chatId, 'Ketik: /cari [nama barang]');
            return;
        }
        $user    = new TelegramUser(['session_state' => 'cari_keyword']);
        $barangs = Barang::where('nama_barang', 'like', "%{$keyword}%")
            ->orWhere('kode_barang', 'like', "%{$keyword}%")->limit(10)->get();

        if ($barangs->isEmpty()) {
            $this->sendMessage($chatId, "❌ Tidak ditemukan barang: <b>{$keyword}</b>");
            return;
        }
        $msg = "🔍 Hasil pencarian <b>\"{$keyword}\"</b>:\n\n";
        foreach ($barangs as $b) {
            $msg .= "• <b>{$b->nama_barang}</b> ({$b->kode_barang}) – Stok: <b>{$b->stok} {$b->satuan}</b> {$b->status_stok}\n";
        }
        $this->sendMessage($chatId, $msg);
    }

    // ─── HELPER ─────────────────────────────────────────────────────────────────

    protected function findBarang(string $keyword): ?Barang
    {
        return Barang::where('kode_barang', $keyword)
            ->orWhere('nama_barang', 'like', "%{$keyword}%")
            ->where('is_active', true)
            ->first();
    }

    protected function notifyAdmins(string $message): void
    {
        $admins = TelegramUser::where('role', 'admin')->where('is_active', true)->get();
        foreach ($admins as $admin) {
            $this->sendMessage($admin->telegram_id, $message);
        }
    }
}
