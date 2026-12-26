<?php
require_admin();

$pengaturan_url = base_url('admin/pengaturan');
$pengaturan_redirect = function () use ($pengaturan_url) {
    echo '<script>window.location.href="' . esc($pengaturan_url) . '";</script>';
    exit;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf(base_url('admin/pengaturan'));
    $aksi = isset($_POST['aksi']) ? $_POST['aksi'] : '';
    if ($aksi === 'reset_no') {
        if (reset_no_pendaftaran()) {
            flash('success', 'Nomor pendaftaran tahun berjalan berhasil direset ke 001.');
            log_activity('reset_no', 'Reset penomoran pendaftaran');
        } else {
            flash('error', 'Gagal mereset nomor pendaftaran.');
        }
        $pengaturan_redirect();
    }
    if ($aksi === 'reset_jadwal') {
        set_option('pendaftaran_start_at', '');
        set_option('pendaftaran_end_at', '');
        set_option('pendaftaran_open_until', '');
        flash('success', 'Jadwal pendaftaran berhasil direset.');
        log_activity('reset_jadwal', 'Reset jadwal pendaftaran');
        $pengaturan_redirect();
    }

    $status_pendaftaran = isset($_POST['status_pendaftaran']) && $_POST['status_pendaftaran'] === 'buka' ? 'buka' : 'tutup';
    $tahun_ajaran = isset($_POST['tahun_ajaran']) ? trim($_POST['tahun_ajaran']) : '';
    $pendaftaran_start_at = isset($_POST['pendaftaran_start_at']) ? trim($_POST['pendaftaran_start_at']) : '';
    $pendaftaran_end_at = isset($_POST['pendaftaran_end_at']) ? trim($_POST['pendaftaran_end_at']) : '';

    // Jika dipaksa BUKA, pastikan jadwal tidak menghalangi (reset jadwal jika kadaluarsa/belum mulai)
    if ($status_pendaftaran === 'buka') {
        $tsNow = time();
        if ($pendaftaran_start_at !== '' && strtotime($pendaftaran_start_at) > $tsNow) {
            $pendaftaran_start_at = '';
        }
        if ($pendaftaran_end_at !== '' && strtotime($pendaftaran_end_at) < $tsNow) {
            $pendaftaran_end_at = '';
        }
    }

    set_option('status_pendaftaran', $status_pendaftaran);
    if ($tahun_ajaran !== '') {
        set_option('tahun_ajaran', $tahun_ajaran);
    }
    if ($pendaftaran_start_at !== '') {
        $dtStart = str_replace('T', ' ', $pendaftaran_start_at) . ':00';
        set_option('pendaftaran_start_at', $dtStart);
    } else {
        set_option('pendaftaran_start_at', '');
    }
    if ($pendaftaran_end_at !== '') {
        $dtEnd = str_replace('T', ' ', $pendaftaran_end_at) . ':00';
        set_option('pendaftaran_end_at', $dtEnd);
    } else {
        set_option('pendaftaran_end_at', '');
    }

    if (isset($_FILES['header_background']) && $_FILES['header_background']['error'] === UPLOAD_ERR_OK) {
        $uploadDir = __DIR__ . '/../../uploads';
        $uploadError = null;
        $newName = secure_uploaded_image($_FILES['header_background'], 'header', $uploadDir, $uploadError);
        if ($newName === null) {
            flash('error', $uploadError ?: 'Background header tidak valid.');
            $pengaturan_redirect();
        }

        $oldBg = basename(get_option('header_background', ''));
        if ($oldBg !== '' && file_exists($uploadDir . '/' . $oldBg)) {
            unlink($uploadDir . '/' . $oldBg);
        }
        set_option('header_background', $newName);
    }

    flash('success', 'Pengaturan berhasil disimpan.');
    log_activity('update_settings', 'Perbarui pengaturan sistem');
    $pengaturan_redirect();
}

// Pastikan status sinkron dengan jadwal (otomatis tutup jika expired)
get_ppdb_status();

$status_pendaftaran = get_option('status_pendaftaran', 'tutup');
$header_background = get_option('header_background', '');
$default_tahun = date('Y') . '/' . (date('Y') + 1);
$tahun_ajaran = get_option('tahun_ajaran', $default_tahun);
$_start_raw = get_option('pendaftaran_start_at', '');
$_end_raw = get_option('pendaftaran_end_at', '');
$_start_val = $_start_raw !== '' ? date('Y-m-d\TH:i', strtotime($_start_raw)) : '';
$_end_val = $_end_raw !== '' ? date('Y-m-d\TH:i', strtotime($_end_raw)) : '';
?>
<div class="container-fluid">

    <div class="d-sm-flex align-items-center justify-content-between mb-4">
        <h1 class="h3 mb-0 text-gray-800">Pengaturan PPDB</h1>
    </div>

    <div class="alert alert-info d-flex align-items-center justify-content-between flex-wrap">
        <div class="mr-3">
            <i class="fas fa-layer-group mr-1"></i>
            Konten teks section landing (Alur, Informasi, Syarat, Fasilitas, dan Kontak) dikelola di menu <strong>Section Landing</strong>.
        </div>
        <a href="<?= esc(base_url('admin/landing')); ?>" class="btn btn-sm btn-info mt-2 mt-sm-0">
            <i class="fas fa-cog"></i> Kelola Section Landing
        </a>
    </div>

    <form action="<?= esc($pengaturan_url); ?>" method="POST" enctype="multipart/form-data">
        <div class="row">
            <div class="col-lg-6">
                <div class="card shadow mb-4">
                    <div class="card-header py-3">
                        <h6 class="m-0 font-weight-bold text-primary">Status Pendaftaran & Tahun Ajaran</h6>
                    </div>
                    <div class="card-body">
                        <div class="form-group">
                            <label>Status Pendaftaran</label>
                            <div class="custom-control custom-radio">
                                <input type="radio" id="statusBuka" name="status_pendaftaran" value="buka"
                                    class="custom-control-input" <?= $status_pendaftaran === 'buka' ? 'checked' : ''; ?>>
                                <label class="custom-control-label" for="statusBuka">Dibuka</label>
                            </div>
                            <div class="custom-control custom-radio">
                                <input type="radio" id="statusTutup" name="status_pendaftaran" value="tutup"
                                    class="custom-control-input" <?= $status_pendaftaran !== 'buka' ? 'checked' : ''; ?>>
                                <label class="custom-control-label" for="statusTutup">Ditutup</label>
                            </div>
                            <div class="mt-3">
                                <button type="submit" name="aksi" value="reset_no" class="btn btn-danger">Reset Nomor Pendaftaran</button>
                                <small class="text-muted d-block mt-1">Mereset urutan nomor, tahun aktif tetap.</small>
                            </div>
                        </div>
                        <div class="form-group mb-0">
                            <label>Tahun Ajaran</label>
                            <input type="text" name="tahun_ajaran" class="form-control"
                                value="<?= esc($tahun_ajaran); ?>" placeholder="contoh: 2025/2026">
                            <small class="text-muted">Gunakan format YYYY/YYYY.</small>
                        </div>
                    </div>
                </div>

                <div class="card shadow mb-4">
                    <div class="card-header py-3">
                        <h6 class="m-0 font-weight-bold text-primary">Jadwal Pendaftaran</h6>
                    </div>
                    <div class="card-body">
                        <div class="form-group">
                            <label>Tanggal Mulai</label>
                            <input type="datetime-local" name="pendaftaran_start_at" class="form-control" value="<?= esc($_start_val); ?>">
                        </div>
                        <div class="form-group">
                            <label>Tanggal Selesai</label>
                            <input type="datetime-local" name="pendaftaran_end_at" class="form-control" value="<?= esc($_end_val); ?>">
                        </div>
                        <small class="text-muted">Status pendaftaran otomatis mengikuti rentang waktu ini.</small>
                        <div class="mt-3">
                            <button type="submit" name="aksi" value="reset_jadwal" class="btn btn-sm btn-danger">Reset Jadwal</button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-lg-6">
                <div class="card shadow mb-4">
                    <div class="card-header py-3">
                        <h6 class="m-0 font-weight-bold text-primary">Background Header</h6>
                    </div>
                    <div class="card-body">
                        <div class="form-group mb-0">
                            <label>Upload Background Header</label>
                            <input type="file" name="header_background" class="form-control-file">
                            <small class="text-muted">Format: JPG/PNG.</small>
                            <?php if ($header_background !== ''): ?>
                            <div class="mt-2">
                                <img src="<?= esc(base_url('uploads/' . $header_background)); ?>" alt="Header"
                                    class="img-fluid rounded">
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <button type="submit" class="btn btn-primary mb-4">Simpan Pengaturan</button>
    </form>

</div>
