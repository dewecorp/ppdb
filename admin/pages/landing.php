<?php
require_admin();

$landing_admin_url = base_url('admin/landing');
$landing_redirect = function () use ($landing_admin_url) {
    echo '<script>window.location.href="' . esc($landing_admin_url) . '";</script>';
    exit;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf($landing_admin_url);
    $aksi = isset($_POST['aksi']) ? (string)$_POST['aksi'] : '';
    $styles = landing_section_style_options();

    if ($aksi === 'tambah') {
        $title = isset($_POST['title']) ? trim((string)$_POST['title']) : '';
        $content = isset($_POST['content']) ? (string)$_POST['content'] : '';
        $style = isset($_POST['style']) ? (string)$_POST['style'] : 'default';
        $isActive = !empty($_POST['is_active']) ? 1 : 0;

        if (!isset($styles[$style])) {
            $style = 'default';
        }
        if ($title === '') {
            flash('error', 'Judul section wajib diisi.');
            $landing_redirect();
        }

        $order = 1;
        if ($res = $mysqli->query('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM landing_sections')) {
            if ($row = $res->fetch_row()) {
                $order = (int)$row[0];
            }
            $res->free();
        }

        $stmt = $mysqli->prepare('INSERT INTO landing_sections (section_key, title, content, style, sort_order, is_active) VALUES (NULL, ?, ?, ?, ?, ?)');
        if ($stmt) {
            $stmt->bind_param('sssii', $title, $content, $style, $order, $isActive);
            if ($stmt->execute()) {
                flash('success', 'Section landing berhasil ditambahkan.');
                log_activity('tambah_section', 'Tambah section landing: ' . $title);
            } else {
                flash('error', 'Gagal menambahkan section landing.');
            }
            $stmt->close();
        } else {
            flash('error', 'Gagal menambahkan section landing.');
        }
        $landing_redirect();
    }

    if ($aksi === 'edit') {
        $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
        $title = isset($_POST['title']) ? trim((string)$_POST['title']) : '';
        $content = isset($_POST['content']) ? (string)$_POST['content'] : '';
        $styleInput = isset($_POST['style']) ? (string)$_POST['style'] : 'default';
        $isActive = !empty($_POST['is_active']) ? 1 : 0;

        if ($title === '') {
            flash('error', 'Judul section wajib diisi.');
            $landing_redirect();
        }

        $current = null;
        if ($stmt = $mysqli->prepare('SELECT id, section_key, content FROM landing_sections WHERE id = ? LIMIT 1')) {
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $res = $stmt->get_result();
            $current = $res ? $res->fetch_assoc() : null;
            $stmt->close();
        }

        if (!$current) {
            flash('error', 'Section landing tidak ditemukan.');
            $landing_redirect();
        }

        $sectionKey = trim((string)($current['section_key'] ?? ''));
        if ($sectionKey !== '') {
            $style = landing_section_builtin_style($sectionKey);
            if ($sectionKey === 'kontak') {
                $content = (string)($current['content'] ?? '');
            }
        } else {
            $style = isset($styles[$styleInput]) ? $styleInput : 'default';
        }

        $stmt = $mysqli->prepare('UPDATE landing_sections SET title = ?, content = ?, style = ?, is_active = ? WHERE id = ?');
        if ($stmt) {
            $stmt->bind_param('sssii', $title, $content, $style, $isActive, $id);
            if ($stmt->execute()) {
                if ($sectionKey !== '') {
                    landing_section_sync_option($sectionKey, $content);
                }
                flash('success', 'Section landing berhasil diperbarui.');
                log_activity('edit_section', 'Perbarui section landing: ' . $title);
            } else {
                flash('error', 'Gagal memperbarui section landing.');
            }
            $stmt->close();
        } else {
            flash('error', 'Gagal memperbarui section landing.');
        }
        $landing_redirect();
    }

    if ($aksi === 'toggle') {
        $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
        $current = null;
        if ($stmt = $mysqli->prepare('SELECT id, title, is_active FROM landing_sections WHERE id = ? LIMIT 1')) {
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $res = $stmt->get_result();
            $current = $res ? $res->fetch_assoc() : null;
            $stmt->close();
        }

        if (!$current) {
            flash('error', 'Section landing tidak ditemukan.');
            $landing_redirect();
        }

        $newActive = (int)$current['is_active'] === 1 ? 0 : 1;
        if ($stmt = $mysqli->prepare('UPDATE landing_sections SET is_active = ? WHERE id = ?')) {
            $stmt->bind_param('ii', $newActive, $id);
            if ($stmt->execute()) {
                flash('success', $newActive === 1 ? 'Section landing berhasil diaktifkan.' : 'Section landing berhasil dinonaktifkan.');
                log_activity('toggle_section', ($newActive === 1 ? 'Aktifkan' : 'Nonaktifkan') . ' section landing: ' . (string)$current['title']);
            } else {
                flash('error', 'Gagal mengubah status section landing.');
            }
            $stmt->close();
        } else {
            flash('error', 'Gagal mengubah status section landing.');
        }
        $landing_redirect();
    }

    if ($aksi === 'hapus') {
        $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
        $current = null;
        if ($stmt = $mysqli->prepare('SELECT id, title FROM landing_sections WHERE id = ? LIMIT 1')) {
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $res = $stmt->get_result();
            $current = $res ? $res->fetch_assoc() : null;
            $stmt->close();
        }

        if (!$current) {
            flash('error', 'Section landing tidak ditemukan.');
            $landing_redirect();
        }

        if ($stmt = $mysqli->prepare('DELETE FROM landing_sections WHERE id = ?')) {
            $stmt->bind_param('i', $id);
            if ($stmt->execute()) {
                landing_sections_normalize_order();
                flash('success', 'Section landing berhasil dihapus.');
                log_activity('hapus_section', 'Hapus section landing: ' . (string)$current['title']);
            } else {
                flash('error', 'Gagal menghapus section landing.');
            }
            $stmt->close();
        } else {
            flash('error', 'Gagal menghapus section landing.');
        }
        $landing_redirect();
    }

    if ($aksi === 'naik' || $aksi === 'turun') {
        $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
        $ids = [];
        if ($res = $mysqli->query('SELECT id FROM landing_sections ORDER BY sort_order ASC, id ASC')) {
            while ($row = $res->fetch_row()) {
                $ids[] = (int)$row[0];
            }
            $res->free();
        }

        $index = array_search($id, $ids, true);
        $swapIndex = false;
        if ($index !== false) {
            $swapIndex = $aksi === 'naik' ? $index - 1 : $index + 1;
        }

        if ($index === false || !isset($ids[$swapIndex])) {
            flash('error', $aksi === 'naik' ? 'Section sudah berada di urutan paling atas.' : 'Section sudah berada di urutan paling bawah.');
            $landing_redirect();
        }

        $tmp = $ids[$index];
        $ids[$index] = $ids[$swapIndex];
        $ids[$swapIndex] = $tmp;

        $stmt = $mysqli->prepare('UPDATE landing_sections SET sort_order = ? WHERE id = ?');
        if ($stmt) {
            foreach ($ids as $i => $sectionId) {
                $order = $i + 1;
                $stmt->bind_param('ii', $order, $sectionId);
                $stmt->execute();
            }
            $stmt->close();
            flash('success', 'Urutan section landing berhasil diperbarui.');
            log_activity('urut_section', 'Ubah urutan section landing');
        } else {
            flash('error', 'Gagal mengubah urutan section landing.');
        }
        $landing_redirect();
    }
}

$styles = landing_section_style_options();
$sections = get_landing_sections(false);
$sectionCount = count($sections);

$sectionTemplates = [
    'kosong' => [
        'label' => 'Kosong (Custom)',
        'title' => '',
        'style' => 'default',
        'content' => '',
    ],
    'jadwal' => [
        'label' => 'Jadwal Pendaftaran',
        'title' => 'Jadwal Pendaftaran PPDB',
        'style' => 'default',
        'content' => <<<'HTML'
<p>Berikut tahapan dan jadwal pelaksanaan PPDB:</p>
<table class="table table-bordered table-striped mb-0">
<thead>
<tr><th>No</th><th>Tahap</th><th>Waktu</th><th>Keterangan</th></tr>
</thead>
<tbody>
<tr><td>1</td><td>Pendaftaran</td><td>Mei - Juni 2026</td><td>Isi formulir pendaftaran online</td></tr>
<tr><td>2</td><td>Verifikasi Berkas</td><td>Juni 2026</td><td>Berkas diperiksa oleh panitia</td></tr>
<tr><td>3</td><td>Seleksi</td><td>Juni 2026</td><td>Seleksi sesuai ketentuan madrasah</td></tr>
<tr><td>4</td><td>Pengumuman</td><td>Juli 2026</td><td>Diumumkan melalui website madrasah</td></tr>
<tr><td>5</td><td>Daftar Ulang</td><td>Juli 2026</td><td>Untuk peserta yang diterima</td></tr>
</tbody>
</table>
HTML,
    ],
    'biaya' => [
        'label' => 'Rincian Biaya',
        'title' => 'Rincian Biaya Pendaftaran',
        'style' => 'default',
        'content' => <<<'HTML'
<p>Estimasi rincian biaya pendidikan peserta didik baru:</p>
<table class="table table-bordered table-striped mb-0">
<thead>
<tr><th>No</th><th>Komponen Biaya</th><th>Keterangan</th></tr>
</thead>
<tbody>
<tr><td>1</td><td>Pendaftaran</td><td>Gratis</td></tr>
<tr><td>2</td><td>Uang Gedung / Pengembangan</td><td>Sesuai ketentuan madrasah</td></tr>
<tr><td>3</td><td>Seragam</td><td>Sesuai ketentuan madrasah</td></tr>
<tr><td>4</td><td>Kegiatan Tahunan</td><td>Sesuai ketentuan madrasah</td></tr>
</tbody>
</table>
<p class="mt-3 mb-0"><em>Catatan: rincian biaya dapat berubah sesuai kebijakan madrasah.</em></p>
HTML,
    ],
    'program' => [
        'label' => 'Program Unggulan',
        'title' => 'Program Unggulan',
        'style' => 'info',
        'content' => <<<'HTML'
<p>Program unggulan yang tersedia bagi peserta didik:</p>
<ul>
<li><strong>Pembelajaran Kurikulum Nasional dan Diniyah</strong> - memadukan ilmu umum dan ilmu agama.</li>
<li><strong>Pembinaan Tahfidz Al-Qur'an</strong> - membiasakan membaca, menghafal, dan memahami Al-Qur'an.</li>
<li><strong>Pembiasaan Akhlak dan Ibadah</strong> - membentuk karakter islami sejak dini.</li>
<li><strong>Ekstrakurikuler</strong> - mengembangkan bakat, minat, dan kreativitas siswa.</li>
</ul>
HTML,
    ],
    'keunggulan' => [
        'label' => 'Keunggulan Madrasah',
        'title' => 'Keunggulan Madrasah',
        'style' => 'default',
        'content' => <<<'HTML'
<p>Alasan memilih madrasah kami:</p>
<ul>
<li>Tenaga pendidik yang kompeten dan peduli terhadap perkembangan siswa.</li>
<li>Lingkungan belajar yang aman, nyaman, dan islami.</li>
<li>Keseimbangan pendidikan umum, keagamaan, dan pengembangan karakter.</li>
<li>Kegiatan belajar mengajar yang aktif dan menyenangkan.</li>
<li>Komunikasi yang baik antara madrasah, siswa, dan orang tua.</li>
</ul>
HTML,
    ],
    'faq' => [
        'label' => 'Pertanyaan Umum (FAQ)',
        'title' => 'Pertanyaan Umum (FAQ)',
        'style' => 'default',
        'content' => <<<'HTML'
<div class="mb-3">
<h5 class="font-weight-bold">Siapa saja yang dapat mendaftar?</h5>
<p class="mb-0">Calon peserta didik baru yang memenuhi persyaratan usia dan administrasi sesuai ketentuan madrasah.</p>
</div>
<div class="mb-3">
<h5 class="font-weight-bold">Bagaimana cara mendaftar?</h5>
<p class="mb-0">Pendaftaran dilakukan melalui tombol <strong>Daftar Sekarang</strong> pada halaman ini dengan mengisi formulir online.</p>
</div>
<div class="mb-3">
<h5 class="font-weight-bold">Dokumen apa saja yang perlu disiapkan?</h5>
<p class="mb-0">Siapkan fotokopi akta kelahiran, kartu keluarga, dan dokumen lain yang dipersyaratkan panitia.</p>
</div>
<div>
<h5 class="font-weight-bold">Bagaimana cara mengetahui hasil seleksi?</h5>
<p class="mb-0">Hasil seleksi akan diumumkan melalui website madrasah atau informasi resmi dari panitia PPDB.</p>
</div>
HTML,
    ],
    'pengumuman' => [
        'label' => 'Pengumuman',
        'title' => 'Pengumuman PPDB',
        'style' => 'abu',
        'content' => <<<'HTML'
<div class="alert alert-warning mb-3" role="alert">
<strong>Pengumuman!</strong> Tuliskan informasi penting terkait PPDB di sini.
</div>
<p>Contoh isi pengumuman: pendaftaran gelombang pertama dibuka sampai kuota terpenuhi. Pastikan data yang diisi benar dan dapat dihubungi.</p>
HTML,
    ],
    'profil' => [
        'label' => 'Profil Madrasah',
        'title' => 'Profil Madrasah',
        'style' => 'default',
        'content' => <<<'HTML'
<p>Tuliskan profil singkat madrasah, visi dan misi, serta komitmen dalam memberikan layanan pendidikan terbaik bagi peserta didik.</p>
<p class="mb-0">Anda dapat mengganti teks ini dengan informasi resmi madrasah.</p>
HTML,
    ],
    'narahubung' => [
        'label' => 'Narahubung Panitia',
        'title' => 'Narahubung Panitia PPDB',
        'style' => 'kontak',
        'content' => <<<'HTML'
<div class="text-center">
<p class="mb-2">Informasi pendaftaran:</p>
<h4 class="font-weight-bold mb-1">Nama Panitia PPDB</h4>
<p class="mb-1">Nomor HP / WhatsApp: 08xxxxxxxxxx</p>
<p class="mb-0">Email: panitia@example.com</p>
</div>
HTML,
    ],
];
?>

<div class="container-fluid">

    <div class="d-sm-flex align-items-center justify-content-between mb-4">
        <div>
            <h1 class="h3 mb-1 text-gray-800">Section Landing</h1>
            <p class="text-muted small mb-0">Tambah, hapus, aktifkan/nonaktifkan, dan atur urutan section pada halaman landing.</p>
        </div>
        <div class="mt-3 mt-sm-0">
            <a href="<?= esc(base_url()); ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary">
                <i class="fas fa-external-link-alt"></i> Lihat Landing
            </a>
            <button type="button" class="btn btn-sm btn-primary" data-toggle="modal" data-target="#modalTambahSection">
                <i class="fas fa-plus"></i> Tambah Section
            </button>
        </div>
    </div>

    <div class="card shadow mb-4">
        <div class="card-header py-3 d-flex align-items-center justify-content-between">
            <h6 class="m-0 font-weight-bold text-primary">Daftar Section Landing</h6>
            <span class="badge badge-primary"><?= $sectionCount; ?> section</span>
        </div>
        <div class="card-body">
            <?php if (empty($sections)): ?>
            <div class="text-center py-5">
                <i class="fas fa-layer-group fa-3x text-gray-300 mb-3"></i>
                <p class="mb-2">Belum ada section di landing.</p>
                <button type="button" class="btn btn-primary btn-sm" data-toggle="modal" data-target="#modalTambahSection">
                    <i class="fas fa-plus"></i> Tambah Section Pertama
                </button>
            </div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table table-bordered align-middle" width="100%" cellspacing="0">
                    <thead>
                        <tr>
                            <th style="width: 70px;" class="text-center">Urutan</th>
                            <th>Judul</th>
                            <th>Tipe</th>
                            <th>Gaya</th>
                            <th class="text-center">Status</th>
                            <th style="width: 310px;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($sections as $index => $section):
                            $sectionId = (int)$section['id'];
                            $sectionKey = trim((string)($section['section_key'] ?? ''));
                            $isActive = (int)$section['is_active'] === 1;
                            $effectiveStyle = $sectionKey !== '' ? landing_section_builtin_style($sectionKey) : (string)($section['style'] ?? 'default');
                            if (!isset($styles[$effectiveStyle])) {
                                $effectiveStyle = 'default';
                            }
                            $styleLabel = $styles[$effectiveStyle];
                            $preview = trim(preg_replace('/\s+/u', ' ', strip_tags((string)($section['content'] ?? ''))));
                            if ($preview === '') {
                                $preview = $sectionKey === 'kontak' ? 'Otomatis dari Data Madrasah' : '-';
                            }
                            if (function_exists('mb_strimwidth')) {
                                $preview = mb_strimwidth($preview, 0, 90, '...');
                            } elseif (strlen($preview) > 90) {
                                $preview = substr($preview, 0, 87) . '...';
                            }
                            $isFirst = $index === 0;
                            $isLast = $index === $sectionCount - 1;
                        ?>
                        <tr>
                            <td class="text-center font-weight-bold"><?= (int)$section['sort_order']; ?></td>
                            <td>
                                <div class="font-weight-bold"><?= esc((string)$section['title']); ?></div>
                                <div class="small text-muted"><?= esc($preview); ?></div>
                            </td>
                            <td>
                                <?php if ($sectionKey !== ''): ?>
                                <span class="badge badge-primary">Bawaan</span>
                                <div class="small text-muted mt-1">#<?= esc($sectionKey); ?></div>
                                <?php else: ?>
                                <span class="badge badge-info">Custom</span>
                                <?php endif; ?>
                            </td>
                            <td><?= esc($styleLabel); ?></td>
                            <td class="text-center">
                                <?php if ($isActive): ?>
                                <span class="badge badge-success">Aktif</span>
                                <?php else: ?>
                                <span class="badge badge-secondary">Nonaktif</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="d-flex flex-wrap" style="gap: 0.35rem;">
                                    <button type="button" class="btn btn-sm btn-warning btn-edit-section"
                                        data-id="<?= $sectionId; ?>"
                                        data-title="<?= esc((string)$section['title']); ?>"
                                        data-content="<?= esc((string)($section['content'] ?? '')); ?>"
                                        data-style="<?= esc($effectiveStyle); ?>"
                                        data-active="<?= $isActive ? '1' : '0'; ?>"
                                        data-key="<?= esc($sectionKey); ?>"
                                        data-toggle="modal" data-target="#modalEditSection">
                                        <i class="fas fa-edit"></i> Edit
                                    </button>

                                    <form method="post" class="d-inline">
                                        <?= csrf_input(); ?>
                                        <input type="hidden" name="aksi" value="toggle">
                                        <input type="hidden" name="id" value="<?= $sectionId; ?>">
                                        <button type="submit" class="btn btn-sm btn-<?= $isActive ? 'secondary' : 'success'; ?>"
                                            title="<?= $isActive ? 'Nonaktifkan section' : 'Aktifkan section'; ?>">
                                            <i class="fas fa-<?= $isActive ? 'toggle-on' : 'toggle-off'; ?>"></i>
                                            <?= $isActive ? 'Nonaktifkan' : 'Aktifkan'; ?>
                                        </button>
                                    </form>

                                    <form method="post" class="d-inline">
                                        <?= csrf_input(); ?>
                                        <input type="hidden" name="aksi" value="naik">
                                        <input type="hidden" name="id" value="<?= $sectionId; ?>">
                                        <button type="submit" class="btn btn-sm btn-light border" title="Naikkan urutan"
                                            <?= $isFirst ? 'disabled' : ''; ?>>
                                            <i class="fas fa-arrow-up"></i>
                                        </button>
                                    </form>

                                    <form method="post" class="d-inline">
                                        <?= csrf_input(); ?>
                                        <input type="hidden" name="aksi" value="turun">
                                        <input type="hidden" name="id" value="<?= $sectionId; ?>">
                                        <button type="submit" class="btn btn-sm btn-light border" title="Turunkan urutan"
                                            <?= $isLast ? 'disabled' : ''; ?>>
                                            <i class="fas fa-arrow-down"></i>
                                        </button>
                                    </form>

                                    <form method="post" class="d-inline form-hapus-section">
                                        <?= csrf_input(); ?>
                                        <input type="hidden" name="aksi" value="hapus">
                                        <input type="hidden" name="id" value="<?= $sectionId; ?>">
                                        <button type="button" class="btn btn-sm btn-danger btn-hapus-section"
                                            data-title="<?= esc((string)$section['title']); ?>">
                                            <i class="fas fa-trash"></i> Hapus
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>

</div>

<div class="modal fade" id="modalTambahSection" tabindex="-1" role="dialog" aria-labelledby="modalTambahSectionLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title" id="modalTambahSectionLabel">Tambah Section Landing</h5>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <form method="post" action="<?= esc($landing_admin_url); ?>">
                <?= csrf_input(); ?>
                <input type="hidden" name="aksi" value="tambah">
                <div class="modal-body">
                    <div class="form-group">
                        <label>Template Section</label>
                        <select id="tambah_section_template" class="form-control">
                            <?php foreach ($sectionTemplates as $templateKey => $template): ?>
                            <option value="<?= esc($templateKey); ?>"><?= esc($template['label']); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <small class="text-muted">Pilih template untuk mengisi judul, gaya tampilan, dan contoh konten otomatis. Semua isian tetap dapat diedit.</small>
                    </div>
                    <div class="form-group">
                        <label>Judul Section *</label>
                        <input type="text" name="title" id="tambah_section_title" class="form-control" maxlength="255" required>
                    </div>
                    <div class="form-group">
                        <label>Gaya Tampilan</label>
                        <select name="style" id="tambah_section_style" class="form-control">
                            <?php foreach ($styles as $styleValue => $styleLabel): ?>
                            <option value="<?= esc($styleValue); ?>"><?= esc($styleLabel); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <small class="text-muted">Pilih tampilan latar section untuk landing.</small>
                    </div>
                    <div class="form-group">
                        <label>Konten</label>
                        <textarea name="content" id="tambah_section_content" class="form-control" rows="10"></textarea>
                        <small class="text-muted">Gunakan toolbar untuk memformat teks, daftar, atau menambah link.</small>
                    </div>
                    <div class="custom-control custom-switch">
                        <input type="checkbox" class="custom-control-input" id="tambah_section_active" name="is_active" value="1" checked>
                        <label class="custom-control-label" for="tambah_section_active">Aktifkan section</label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary">Simpan Section</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="modalEditSection" tabindex="-1" role="dialog" aria-labelledby="modalEditSectionLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header bg-warning text-white">
                <h5 class="modal-title" id="modalEditSectionLabel">Edit Section Landing</h5>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <form method="post" action="<?= esc($landing_admin_url); ?>">
                <?= csrf_input(); ?>
                <input type="hidden" name="aksi" value="edit">
                <input type="hidden" name="id" id="edit_section_id" value="">
                <div class="modal-body">
                    <div class="alert alert-light border small d-none" id="editBuiltinNote"></div>
                    <div class="form-group">
                        <label>Judul Section *</label>
                        <input type="text" name="title" id="edit_section_title" class="form-control" maxlength="255" required>
                    </div>
                    <div class="form-group" id="editStyleGroup">
                        <label>Gaya Tampilan</label>
                        <select name="style" id="edit_section_style" class="form-control">
                            <?php foreach ($styles as $styleValue => $styleLabel): ?>
                            <option value="<?= esc($styleValue); ?>"><?= esc($styleLabel); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group" id="editContentGroup">
                        <label>Konten</label>
                        <textarea name="content" id="edit_section_content" class="form-control" rows="10"></textarea>
                        <small class="text-muted">Gunakan toolbar untuk memformat teks, daftar, atau menambah link.</small>
                    </div>
                    <div class="alert alert-info small d-none" id="editKontakNote">
                        Konten section kontak diambil otomatis dari menu Data Madrasah (alamat, email, website, dan nomor HP).
                    </div>
                    <div class="custom-control custom-switch">
                        <input type="checkbox" class="custom-control-input" id="edit_section_active" name="is_active" value="1">
                        <label class="custom-control-label" for="edit_section_active">Aktifkan section</label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-warning">Simpan Perubahan</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
    window.initEditors = function () {
        if (!window.jQuery) return;

        (function ($) {
            if ($.fn.landingSectionEditor) return;

            $.fn.landingSectionEditor = function () {
                return this.each(function () {
                    var $textarea = $(this);
                    if ($textarea.data('landingEditorReady')) return;
                    $textarea.data('landingEditorReady', true);

                    var initial = $textarea.val() || '';
                    var $wrapper = $('<div class="wysihtml5-wrapper mb-2"></div>');
                    var $toolbar = $('<div class="btn-toolbar mb-2 wysihtml5-toolbar" role="toolbar"></div>');

                    var groups = [
                        [
                            { cmd: 'bold', icon: 'fa-bold', title: 'Tebal' },
                            { cmd: 'italic', icon: 'fa-italic', title: 'Miring' },
                            { cmd: 'underline', icon: 'fa-underline', title: 'Garis bawah' }
                        ],
                        [
                            { cmd: 'insertUnorderedList', icon: 'fa-list-ul', title: 'Bullet' },
                            { cmd: 'insertOrderedList', icon: 'fa-list-ol', title: 'Numbered' }
                        ],
                        [
                            { cmd: 'justifyLeft', icon: 'fa-align-left', title: 'Rata kiri' },
                            { cmd: 'justifyCenter', icon: 'fa-align-center', title: 'Rata tengah' },
                            { cmd: 'justifyRight', icon: 'fa-align-right', title: 'Rata kanan' }
                        ],
                        [
                            { cmd: 'createLink', icon: 'fa-link', title: 'Tambah link' },
                            { cmd: 'removeFormat', icon: 'fa-eraser', title: 'Bersihkan format' }
                        ]
                    ];

                    $.each(groups, function (_, groupButtons) {
                        var $group = $('<div class="btn-group mr-2" role="group"></div>');
                        $.each(groupButtons, function (_, b) {
                            var $btn = $('<button type="button" class="btn btn-sm btn-light border"></button>');
                            $btn.attr('data-command', b.cmd);
                            $btn.attr('title', b.title);
                            $btn.append($('<i class="fas ' + b.icon + '"></i>'));
                            $group.append($btn);
                        });
                        $toolbar.append($group);
                    });

                    var $editor = $('<div class="wysihtml5-editor form-control" contenteditable="true"></div>');
                    $editor.html(initial);

                    $textarea.after($wrapper);
                    $wrapper.append($toolbar).append($editor);
                    $textarea.hide();

                    $toolbar.on('click', 'button[data-command]', function (e) {
                        e.preventDefault();
                        var cmd = $(this).attr('data-command');
                        $editor.focus();
                        if (cmd === 'createLink') {
                            var url = window.prompt('Masukkan URL', 'https://');
                            if (url) {
                                if (!/^https?:\/\//i.test(url)) {
                                    url = 'http://' + url;
                                }
                                document.execCommand('createLink', false, url);
                            }
                            return;
                        }
                        document.execCommand(cmd, false, null);
                    });

                    var sync = function () {
                        $textarea.val($editor.html());
                    };

                    $editor.on('keyup blur input', sync);
                    $textarea.closest('form').on('submit', sync);
                    $textarea.data('landingEditor', $editor);
                });
            };

            $('#tambah_section_content, #edit_section_content').landingSectionEditor();
        })(jQuery);
    };
</script>

<script>
    var LANDING_SECTION_TEMPLATES = <?= json_encode($sectionTemplates, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>;

    document.addEventListener('DOMContentLoaded', function () {
        if (!window.jQuery) return;
        var $ = window.jQuery;

        var setEditorContent = function ($textarea, html) {
            $textarea.val(html);
            var $editor = $textarea.data('landingEditor');
            if ($editor && $editor.length) {
                $editor.html(html);
            }
        };

        var applySectionTemplate = function (templateKey) {
            var template = LANDING_SECTION_TEMPLATES[templateKey];
            if (!template) return;
            $('#tambah_section_title').val(template.title || '');
            $('#tambah_section_style').val(template.style || 'default');
            setEditorContent($('#tambah_section_content'), template.content || '');
        };

        $('#tambah_section_template').on('change', function () {
            applySectionTemplate($(this).val());
        });

        $(document).on('click', '.btn-edit-section', function () {
            var $btn = $(this);
            var key = $btn.attr('data-key') || '';
            var style = $btn.attr('data-style') || 'default';
            var active = $btn.attr('data-active') === '1';
            var content = $btn.attr('data-content') || '';

            $('#edit_section_id').val($btn.attr('data-id') || '');
            $('#edit_section_title').val($btn.attr('data-title') || '');
            $('#edit_section_style').val(style);
            $('#edit_section_active').prop('checked', active);
            setEditorContent($('#edit_section_content'), content);

            if (key !== '') {
                $('#editStyleGroup').hide();
                $('#editBuiltinNote').removeClass('d-none').text('Section bawaan (' + key + '). Gaya tampilan mengikuti desain bawaan.');
            } else {
                $('#editStyleGroup').show();
                $('#editBuiltinNote').addClass('d-none');
            }

            if (key === 'kontak') {
                $('#editContentGroup').hide();
                $('#editKontakNote').removeClass('d-none');
            } else {
                $('#editContentGroup').show();
                $('#editKontakNote').addClass('d-none');
            }
        });

        $('#modalTambahSection').on('hidden.bs.modal', function () {
            var form = this.querySelector('form');
            if (form) form.reset();
            setEditorContent($('#tambah_section_content'), '');
            $('#tambah_section_active').prop('checked', true);
        });

        $('#modalTambahSection').on('shown.bs.modal', function () {
            $('#tambah_section_title').trigger('focus');
        });

        $(document).on('click', '.btn-hapus-section', function () {
            var $btn = $(this);
            var form = $btn.closest('form');
            var title = $btn.attr('data-title') || 'section ini';

            Swal.fire({
                title: 'Hapus Section?',
                text: 'Section "' + title + '" akan dihapus permanen dari landing.',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Ya, hapus',
                cancelButtonText: 'Batal'
            }).then(function (result) {
                if (result.isConfirmed && form) {
                    form.submit();
                }
            });
        });
    });
</script>
