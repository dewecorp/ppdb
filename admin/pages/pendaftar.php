<?php
function redirect_to_pendaftar(): void
{
    echo '<script>window.location.href="' . base_url('admin/pendaftar') . '";</script>';
    exit;
}

function pendaftar_post(string $key, string $default = ''): string
{
    return isset($_POST[$key]) ? trim((string)$_POST[$key]) : $default;
}

function pendaftar_valid_name(string $name): bool
{
    return preg_match('/^[a-zA-Z\x{00C0}-\x{024F}\s\'.,-]*$/u', $name) === 1;
}

function pendaftar_payload(): array
{
    return [
        'nama_lengkap' => pendaftar_post('nama_lengkap'),
        'nik' => pendaftar_post('nik'),
        'kk' => pendaftar_post('kk'),
        'jenis_kelamin' => pendaftar_post('jenis_kelamin'),
        'tempat_lahir' => pendaftar_post('tempat_lahir'),
        'tanggal_lahir' => pendaftar_post('tanggal_lahir'),
        'alamat' => pendaftar_post('alamat'),
        'status_keluarga' => pendaftar_post('status_keluarga'),
        'anak_ke' => pendaftar_post('anak_ke'),
        'jumlah_saudara' => pendaftar_post('jumlah_saudara'),
        'asal_tk' => pendaftar_post('asal_tk'),
        'nama_ayah' => pendaftar_post('nama_ayah'),
        'nama_ibu' => pendaftar_post('nama_ibu'),
        'pekerjaan_ayah' => pendaftar_post('pekerjaan_ayah'),
        'pekerjaan_ibu' => pendaftar_post('pekerjaan_ibu'),
        'nama_wali' => pendaftar_post('nama_wali'),
        'pekerjaan_wali' => pendaftar_post('pekerjaan_wali'),
        'email' => pendaftar_post('email'),
        'hp' => pendaftar_post('hp'),
        'kip' => isset($_POST['kip']) ? 'Ya' : 'Tidak',
        'pkh' => isset($_POST['pkh']) ? 'Ya' : 'Tidak',
    ];
}

function validate_pendaftar_payload(array $data): ?string
{
    $required = [
        'nama_lengkap',
        'nik',
        'kk',
        'jenis_kelamin',
        'tempat_lahir',
        'tanggal_lahir',
        'alamat',
        'status_keluarga',
        'anak_ke',
        'jumlah_saudara',
        'asal_tk',
        'nama_ayah',
        'nama_ibu',
        'pekerjaan_ayah',
        'pekerjaan_ibu',
        'nama_wali',
        'pekerjaan_wali',
        'hp',
    ];
    foreach ($required as $field) {
        if ($data[$field] === '') {
            return 'Mohon lengkapi seluruh isian wajib.';
        }
    }

    foreach (['nama_lengkap' => 'Nama lengkap', 'nama_ayah' => 'Nama ayah', 'nama_ibu' => 'Nama ibu', 'nama_wali' => 'Nama wali'] as $field => $label) {
        if ($data[$field] !== '' && !pendaftar_valid_name($data[$field])) {
            return $label . ' hanya boleh mengandung huruf, spasi, apostrof, titik, koma, dan tanda hubung.';
        }
    }

    return null;
}

$total_pendaftar = count_pendaftar();
$is_admin_user = is_admin();
$total_laki_laki = 0;
$total_perempuan = 0;

if ($genderResult = $mysqli->query("SELECT jenis_kelamin, COUNT(*) AS total FROM pendaftar GROUP BY jenis_kelamin")) {
    while ($genderRow = $genderResult->fetch_assoc()) {
        $gender = strtolower(trim((string)($genderRow['jenis_kelamin'] ?? '')));
        $count = (int)($genderRow['total'] ?? 0);
        if ($gender === 'laki-laki' || $gender === 'l') {
            $total_laki_laki += $count;
        } elseif ($gender === 'perempuan' || $gender === 'p') {
            $total_perempuan += $count;
        }
    }
    $genderResult->free();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf(base_url('admin/pendaftar'));
    $aksi = isset($_POST['aksi']) ? $_POST['aksi'] : '';

    if ($aksi === 'tambah') {
        $data = pendaftar_payload();
        $error = validate_pendaftar_payload($data);
        if ($error !== null) {
            flash('error', $error);
            redirect_to_pendaftar();
        }

        $duplicate = pendaftar_duplicate_exists($data);
        if ($duplicate !== null) {
            flash('error', pendaftar_duplicate_message($duplicate));
            redirect_to_pendaftar();
        }

        $no_pendaftaran = generate_no_pendaftaran();
        $stmt = $mysqli->prepare('INSERT INTO pendaftar (no_pendaftaran, nama_lengkap, nik, kk, jenis_kelamin, tempat_lahir, tanggal_lahir, alamat, status_keluarga, anak_ke, jumlah_saudara, asal_tk, nama_ayah, nama_ibu, pekerjaan_ayah, pekerjaan_ibu, nama_wali, pekerjaan_wali, email, hp, kip, pkh, status_daftar, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,? ,"proses", NOW())');
        if ($stmt) {
            $stmt->bind_param(
                'sssssssssiisssssssssss',
                $no_pendaftaran,
                $data['nama_lengkap'],
                $data['nik'],
                $data['kk'],
                $data['jenis_kelamin'],
                $data['tempat_lahir'],
                $data['tanggal_lahir'],
                $data['alamat'],
                $data['status_keluarga'],
                $data['anak_ke'],
                $data['jumlah_saudara'],
                $data['asal_tk'],
                $data['nama_ayah'],
                $data['nama_ibu'],
                $data['pekerjaan_ayah'],
                $data['pekerjaan_ibu'],
                $data['nama_wali'],
                $data['pekerjaan_wali'],
                $data['email'],
                $data['hp'],
                $data['kip'],
                $data['pkh']
            );
            if ($stmt->execute()) {
                flash('success', 'Pendaftar berhasil ditambahkan. Nomor pendaftaran: ' . $no_pendaftaran);
                log_activity('create_pendaftar', 'Tambah pendaftar ' . $data['nama_lengkap'] . ' (' . $no_pendaftaran . ')');
            } else {
                flash('error', 'Gagal menambahkan pendaftar.');
            }
            $stmt->close();
        } else {
            flash('error', 'Gagal menyiapkan penyimpanan pendaftar.');
        }
        redirect_to_pendaftar();
    }

    if ($aksi === 'edit' && isset($_POST['id'])) {
        $id = (int)$_POST['id'];
        $data = pendaftar_payload();
        $error = validate_pendaftar_payload($data);
        if ($error !== null) {
            flash('error', $error);
            redirect_to_pendaftar();
        }

        $duplicate = pendaftar_duplicate_exists($data, $id);
        if ($duplicate !== null) {
            flash('error', pendaftar_duplicate_message($duplicate));
            redirect_to_pendaftar();
        }

        $currentPendaftar = null;
        if ($currentStmt = $mysqli->prepare('SELECT no_pendaftaran, nama_lengkap FROM pendaftar WHERE id = ? LIMIT 1')) {
            $currentStmt->bind_param('i', $id);
            $currentStmt->execute();
            $currentResult = $currentStmt->get_result();
            $currentPendaftar = $currentResult->fetch_assoc() ?: null;
            $currentStmt->close();
        }

        $stmt = $mysqli->prepare('UPDATE pendaftar SET nama_lengkap=?, nik=?, kk=?, jenis_kelamin=?, tempat_lahir=?, tanggal_lahir=?, alamat=?, status_keluarga=?, anak_ke=?, jumlah_saudara=?, asal_tk=?, nama_ayah=?, nama_ibu=?, pekerjaan_ayah=?, pekerjaan_ibu=?, nama_wali=?, pekerjaan_wali=?, email=?, hp=?, kip=?, pkh=? WHERE id=?');
        if ($stmt) {
            $stmt->bind_param(
                'ssssssssiisssssssssssi',
                $data['nama_lengkap'],
                $data['nik'],
                $data['kk'],
                $data['jenis_kelamin'],
                $data['tempat_lahir'],
                $data['tanggal_lahir'],
                $data['alamat'],
                $data['status_keluarga'],
                $data['anak_ke'],
                $data['jumlah_saudara'],
                $data['asal_tk'],
                $data['nama_ayah'],
                $data['nama_ibu'],
                $data['pekerjaan_ayah'],
                $data['pekerjaan_ibu'],
                $data['nama_wali'],
                $data['pekerjaan_wali'],
                $data['email'],
                $data['hp'],
                $data['kip'],
                $data['pkh'],
                $id
            );
            if ($stmt->execute()) {
                flash('success', 'Data pendaftar berhasil diperbarui.');
                $noPendaftaranLog = $currentPendaftar['no_pendaftaran'] ?? ('ID ' . $id);
                $namaSebelumLog = $currentPendaftar['nama_lengkap'] ?? '-';
                log_activity('update_pendaftar', 'Edit pendaftar ' . $data['nama_lengkap'] . ' (' . $noPendaftaranLog . '), nama sebelumnya: ' . $namaSebelumLog);
            } else {
                flash('error', 'Gagal memperbarui data pendaftar.');
            }
            $stmt->close();
        } else {
            flash('error', 'Gagal menyiapkan pembaruan pendaftar.');
        }
        redirect_to_pendaftar();
    }

    if (!$is_admin_user) {
        flash('error', 'Panitia hanya dapat menambah dan mengedit data pendaftar.');
        redirect_to_pendaftar();
    }

    if ($aksi === 'reset_total') {
        $okDelete = @$mysqli->query('DELETE FROM pendaftar');
        $okReset = reset_no_pendaftaran();
        if ($okDelete) {
            if ($okReset) {
                flash('success', 'Semua data pendaftar dihapus dan nomor pendaftaran direset.');
            } else {
                flash('success', 'Semua data pendaftar dihapus. Nomor pendaftaran gagal direset.');
            }
            log_activity('reset_total', 'Hapus semua pendaftar & reset nomor');
        } else {
            flash('error', 'Gagal menghapus semua data pendaftar.');
        }
        redirect_to_pendaftar();
    }

    if ($aksi === 'ubah_status' && isset($_POST['id'], $_POST['status'])) {
        $id = (int)$_POST['id'];
        $status = $_POST['status'] === 'diterima' ? 'diterima' : ($_POST['status'] === 'ditolak' ? 'ditolak' : 'proses');
        $stmt = $mysqli->prepare('UPDATE pendaftar SET status_daftar=? WHERE id=?');
        if ($stmt) {
            $stmt->bind_param('si', $status, $id);
            $stmt->execute();
            $stmt->close();
            flash('success', 'Status pendaftar berhasil diperbarui.');
            log_activity('update_pendaftar_status', 'Ubah status pendaftar ID ' . $id . ' menjadi ' . $status);
        } else {
            flash('error', 'Gagal memperbarui status pendaftar.');
        }
        redirect_to_pendaftar();
    }

    if ($aksi === 'hapus' && isset($_POST['id'])) {
        $id = (int)$_POST['id'];
        $stmt = $mysqli->prepare('DELETE FROM pendaftar WHERE id=?');
        if ($stmt) {
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $stmt->close();
            flash('success', 'Data pendaftar berhasil dihapus.');
            log_activity('delete_pendaftar', 'Hapus pendaftar ID ' . $id);
        } else {
            flash('error', 'Gagal menghapus data pendaftar.');
        }
        redirect_to_pendaftar();
    }

    if ($aksi === 'hapus_terpilih' && !empty($_POST['ids']) && is_array($_POST['ids'])) {
        $ids = array_map('intval', $_POST['ids']);
        if (!empty($ids)) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $types = str_repeat('i', count($ids));
            $sql = "DELETE FROM pendaftar WHERE id IN ($placeholders)";
            $stmt = $mysqli->prepare($sql);
            if ($stmt) {
                $stmt->bind_param($types, ...$ids);
                $stmt->execute();
                $stmt->close();
                flash('success', 'Data terpilih berhasil dihapus.');
                log_activity('delete_pendaftar_bulk', 'Hapus pendaftar bulk jumlah ' . count($ids));
            } else {
                flash('error', 'Gagal menghapus data terpilih.');
            }
        }
        redirect_to_pendaftar();
    }
}

$pendaftar = [];
if ($result = $mysqli->query('SELECT * FROM pendaftar ORDER BY created_at DESC')) {
    while ($row = $result->fetch_assoc()) {
        $pendaftar[] = $row;
    }
    $result->free();
}
?>
<div class="container-fluid">

    <div class="d-sm-flex align-items-center justify-content-between mb-4">
        <h1 class="h3 mb-0 text-gray-800">Data Pendaftar</h1>
        <button type="button" class="btn btn-primary btn-sm mt-3 mt-sm-0" data-toggle="modal" data-target="#modalTambahPendaftar">
            <i class="fas fa-user-plus"></i> Tambah Pendaftar
        </button>
    </div>

    <div class="card shadow mb-4">
        <div class="card-header py-3 d-flex flex-wrap justify-content-between align-items-center">
            <h6 class="m-0 font-weight-bold text-primary">
                Daftar Pendaftar
                <span class="badge badge-pill badge-primary ml-2">Total: <?= (int)$total_pendaftar; ?></span>
                <span class="badge badge-pill badge-info ml-1">Laki-laki: <?= (int)$total_laki_laki; ?></span>
                <span class="badge badge-pill badge-danger ml-1">Perempuan: <?= (int)$total_perempuan; ?></span>
            </h6>
            <div class="mt-2 mt-sm-0">
                <a href="export_pendaftar_excel.php" class="btn btn-sm btn-success">
                    <i class="fas fa-file-excel"></i> Ekspor Excel
                </a>
                <a href="cetak_semua_kartu.php" target="_blank" class="btn btn-sm btn-info">
                    <i class="fas fa-id-card"></i> Cetak Semua Kartu
                </a>
                <a href="laporan_pendaftar.php" target="_blank" class="btn btn-sm btn-secondary">
                    <i class="fas fa-print"></i> Cetak Rekap
                </a>
                <?php if ($is_admin_user): ?>
                <button type="button" class="btn btn-sm btn-danger" id="btnHapusTerpilih">
                    <i class="fas fa-trash-alt"></i> Hapus Terpilih
                </button>
                <button type="button" class="btn btn-sm btn-outline-danger" id="btnResetTotal">
                    <i class="fas fa-exclamation-triangle"></i> Reset Total
                </button>
                <?php endif; ?>
            </div>
        </div>
        <div class="card-body">
            <form id="formPendaftar" method="post">
                <input type="hidden" name="aksi" id="aksiGlobal" value="">
                <input type="hidden" name="id" id="idGlobal" value="">
                <input type="hidden" name="status" id="statusGlobal" value="">
                <div class="table-responsive pendaftar-table-wrap">
                    <table id="tablePendaftar" class="table table-bordered datatable" width="100%" cellspacing="0">
                        <thead>
                            <tr>
                                <?php if ($is_admin_user): ?>
                                <th class="pendaftar-col-check"><input type="checkbox" id="checkAll" aria-label="Pilih semua"></th>
                                <?php endif; ?>
                                <th class="pendaftar-col-expand" aria-label="Detail"></th>
                                <th class="pendaftar-col-no">No</th>
                                <th class="pendaftar-col-reg">No Pendaftaran</th>
                                <th class="pendaftar-col-nama">Nama Pendaftar</th>
                                <th class="pendaftar-col-jk">Jenis Kelamin</th>
                                <th class="pendaftar-col-status">Status Daftar</th>
                                <th class="pendaftar-extra">Tempat, Tgl Lahir</th>
                                <th class="pendaftar-extra">NIK</th>
                                <th class="pendaftar-extra">KK</th>
                                <th class="pendaftar-extra">Alamat</th>
                                <th class="pendaftar-extra">Status Keluarga</th>
                                <th class="pendaftar-extra">Anak Ke / Jml Saudara</th>
                                <th class="pendaftar-extra">Asal TK / RA</th>
                                <th class="pendaftar-extra">Nama Ayah</th>
                                <th class="pendaftar-extra">Pekerjaan Ayah</th>
                                <th class="pendaftar-extra">Nama Ibu</th>
                                <th class="pendaftar-extra">Pekerjaan Ibu</th>
                                <th class="pendaftar-extra">Nama Wali</th>
                                <th class="pendaftar-extra">Pekerjaan Wali</th>
                                <th class="pendaftar-extra">Email</th>
                                <th class="pendaftar-extra">No HP</th>
                                <th class="pendaftar-extra">KIP</th>
                                <th class="pendaftar-extra">PKH</th>
                                <th class="pendaftar-col-aksi">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $no = 1; foreach ($pendaftar as $row): ?>
                            <tr>
                                <?php if ($is_admin_user): ?>
                                <td class="pendaftar-col-check">
                                    <input type="checkbox" name="ids[]" value="<?= (int)$row['id']; ?>"
                                        class="check-item" aria-label="Pilih pendaftar <?= esc($row['nama_lengkap']); ?>">
                                </td>
                                <?php endif; ?>
                                <td class="pendaftar-col-expand">
                                    <button type="button" class="btn btn-sm btn-outline-primary btn-expand-pendaftar"
                                        aria-expanded="false" aria-label="Buka detail pendaftar" title="Buka detail">+</button>
                                </td>
                                <td class="pendaftar-col-no"><?= $no++; ?></td>
                                <td class="pendaftar-col-reg" title="<?= esc($row['no_pendaftaran']); ?>"><?= esc($row['no_pendaftaran']); ?></td>
                                <td class="pendaftar-col-nama" title="<?= esc($row['nama_lengkap']); ?>"><?= esc($row['nama_lengkap']); ?></td>
                                <td class="pendaftar-col-jk"><?= esc($row['jenis_kelamin']); ?></td>
                                <td class="pendaftar-col-status">
                                    <?php if ($row['status_daftar'] === 'diterima'): ?>
                                    <span class="badge badge-success">Diterima</span>
                                    <?php elseif ($row['status_daftar'] === 'ditolak'): ?>
                                    <span class="badge badge-danger">Ditolak</span>
                                    <?php else: ?>
                                    <span class="badge badge-warning">Proses</span>
                                    <?php endif; ?>
                                </td>
                                <td class="pendaftar-extra"><?= esc($row['tempat_lahir']); ?>, <?= esc(format_tanggal($row['tanggal_lahir'])); ?></td>
                                <td class="pendaftar-extra"><?= esc($row['nik']); ?></td>
                                <td class="pendaftar-extra"><?= esc($row['kk']); ?></td>
                                <td class="pendaftar-extra"><?= esc($row['alamat']); ?></td>
                                <td class="pendaftar-extra"><?= esc($row['status_keluarga']); ?></td>
                                <td class="pendaftar-extra"><?= esc((string)$row['anak_ke']); ?> / <?= esc((string)$row['jumlah_saudara']); ?></td>
                                <td class="pendaftar-extra"><?= esc($row['asal_tk']); ?></td>
                                <td class="pendaftar-extra"><?= esc($row['nama_ayah']); ?></td>
                                <td class="pendaftar-extra"><?= esc($row['pekerjaan_ayah']); ?></td>
                                <td class="pendaftar-extra"><?= esc($row['nama_ibu']); ?></td>
                                <td class="pendaftar-extra"><?= esc($row['pekerjaan_ibu']); ?></td>
                                <td class="pendaftar-extra"><?= esc($row['nama_wali']); ?></td>
                                <td class="pendaftar-extra"><?= esc($row['pekerjaan_wali']); ?></td>
                                <td class="pendaftar-extra"><?= esc($row['email']); ?></td>
                                <td class="pendaftar-extra"><?= esc($row['hp']); ?></td>
                                <td class="pendaftar-extra"><?= esc($row['kip']); ?></td>
                                <td class="pendaftar-extra"><?= esc($row['pkh']); ?></td>
                                <td class="pendaftar-col-aksi">
                                    <?php $rowJson = htmlspecialchars(json_encode($row, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP), ENT_QUOTES, 'UTF-8'); ?>
                                    <button type="button" class="btn btn-sm btn-warning btn-edit-pendaftar mb-1"
                                        data-pendaftar="<?= $rowJson; ?>" data-toggle="modal" data-target="#modalEditPendaftar">
                                        Edit
                                    </button>
                                    <a href="cetak_kartu.php?id=<?= (int)$row['id']; ?>" target="_blank"
                                        class="btn btn-sm btn-info mb-1">
                                        Kartu
                                    </a>
                                    <?php if ($is_admin_user): ?>
                                    <button type="button" class="btn btn-sm btn-success btn-status mb-1"
                                        data-id="<?= (int)$row['id']; ?>" data-status="diterima">
                                        Terima
                                    </button>
                                    <button type="button" class="btn btn-sm btn-warning btn-status mb-1"
                                        data-id="<?= (int)$row['id']; ?>" data-status="ditolak">
                                        Tolak
                                    </button>
                                    <button type="button" class="btn btn-sm btn-danger btn-hapus mb-1"
                                        data-id="<?= (int)$row['id']; ?>">
                                        Hapus
                                    </button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </form>
        </div>
    </div>

</div>

<style>
    #tablePendaftar {
        width: 100% !important;
        table-layout: fixed;
        font-size: 0.78rem;
    }

    .pendaftar-table-wrap {
        width: 100%;
        max-width: 100%;
        max-height: none;
        overflow-x: hidden !important;
        overflow-y: visible;
    }

    #tablePendaftar .pendaftar-extra {
        display: none !important;
    }

    #tablePendaftar thead th {
        text-align: center;
        vertical-align: middle;
        padding: 0.5rem 0.35rem;
        font-size: 0.75rem;
        white-space: normal;
        word-break: normal;
        overflow-wrap: normal;
        line-height: 1.2;
    }

    #tablePendaftar thead th.sorting,
    #tablePendaftar thead th.sorting_asc,
    #tablePendaftar thead th.sorting_desc {
        padding-right: 1.2rem;
        cursor: pointer;
    }

    #tablePendaftar thead th.sorting::before,
    #tablePendaftar thead th.sorting::after {
        right: 4px;
        opacity: 0 !important;
    }

    #tablePendaftar thead th.sorting:not(.sorting_asc):not(.sorting_desc):hover::before,
    #tablePendaftar thead th.sorting:not(.sorting_asc):not(.sorting_desc):hover::after {
        opacity: 0.35 !important;
    }

    #tablePendaftar thead th.sorting_asc::before,
    #tablePendaftar thead th.sorting_desc::after {
        opacity: 1 !important;
    }

    #tablePendaftar thead th.sorting_asc::after,
    #tablePendaftar thead th.sorting_desc::before {
        opacity: 0 !important;
    }

    #tablePendaftar thead th.sorting_disabled::before,
    #tablePendaftar thead th.sorting_disabled::after {
        content: none !important;
        display: none !important;
    }

    #tablePendaftar tbody td {
        vertical-align: middle;
        padding: 0.45rem 0.4rem;
        line-height: 1.25;
        white-space: normal;
        word-break: break-word;
        text-align: center;
    }

    #tablePendaftar .pendaftar-col-check { width: 32px; }
    #tablePendaftar .pendaftar-col-expand { width: 34px; }
    #tablePendaftar .pendaftar-col-no { width: 34px; }
    #tablePendaftar .pendaftar-col-reg { width: 100px; }
    #tablePendaftar .pendaftar-col-jk { width: 78px; }
    #tablePendaftar .pendaftar-col-status { width: 74px; }
    #tablePendaftar .pendaftar-col-aksi { width: 150px; }

    #tablePendaftar th,
    #tablePendaftar td {
        box-sizing: border-box;
    }

    #tablePendaftar td.pendaftar-col-no,
    #tablePendaftar td.pendaftar-col-reg,
    #tablePendaftar td.pendaftar-col-jk,
    #tablePendaftar td.pendaftar-col-status {
        white-space: nowrap;
    }

    #tablePendaftar td.pendaftar-col-reg,
    #tablePendaftar td.pendaftar-col-nama {
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    #tablePendaftar td.pendaftar-col-nama {
        text-align: left;
        font-weight: 600;
    }

    #tablePendaftar .btn-expand-pendaftar {
        width: 26px;
        height: 26px;
        padding: 0;
        font-size: 0.95rem;
        font-weight: 800;
        line-height: 1;
        border-radius: 50%;
    }

    #tablePendaftar .pendaftar-col-aksi {
        white-space: normal;
    }

    #tablePendaftar .pendaftar-col-aksi .btn {
        font-size: 0.68rem;
        padding: 0.16rem 0.32rem;
        margin: 0.08rem 0.04rem;
    }

    #tablePendaftar tbody tr.pendaftar-detail-row > td {
        padding: 0.7rem 0.8rem !important;
        background: #f8f9fc;
        text-align: left !important;
        white-space: normal !important;
    }

    #tablePendaftar tbody tr.pendaftar-detail-row > td::before {
        display: none !important;
    }

    .pendaftar-detail-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
        gap: 0.55rem 1rem;
        max-width: 100%;
    }

    .pendaftar-detail-item {
        min-width: 0;
        padding-bottom: 0.35rem;
        border-bottom: 1px dashed #d1d3e2;
    }

    .pendaftar-detail-label {
        display: block;
        margin-bottom: 0.1rem;
        color: #6e707e !important;
        font-size: 0.68rem;
        font-weight: 700;
        letter-spacing: 0.02em;
        text-transform: uppercase;
    }

    .pendaftar-detail-value {
        display: block;
        color: #000 !important;
        font-size: 0.78rem;
        white-space: pre-wrap;
        overflow-wrap: anywhere;
    }

    #tablePendaftar_wrapper .pendaftar-toolbar,
    #tablePendaftar_wrapper .pendaftar-footer {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 0.35rem 0.75rem;
        min-width: 0;
        max-width: 100%;
    }

    #tablePendaftar_wrapper .pendaftar-toolbar { margin-bottom: 0.65rem; }
    #tablePendaftar_wrapper .pendaftar-footer { margin-top: 0.65rem; }

    #tablePendaftar_wrapper .pendaftar-toolbar-left,
    #tablePendaftar_wrapper .pendaftar-toolbar-right,
    #tablePendaftar_wrapper .pendaftar-footer-info,
    #tablePendaftar_wrapper .pendaftar-footer-pages {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 0.3rem 0.5rem;
        min-width: 0;
        max-width: 100%;
    }

    #tablePendaftar_wrapper .dataTables_length,
    #tablePendaftar_wrapper .dt-buttons,
    #tablePendaftar_wrapper .dataTables_filter,
    #tablePendaftar_wrapper .dataTables_info,
    #tablePendaftar_wrapper .dataTables_paginate {
        float: none !important;
        margin: 0;
        padding: 0;
    }

    #tablePendaftar_wrapper .dataTables_filter { text-align: left; }

    #tablePendaftar_wrapper .dataTables_filter label,
    #tablePendaftar_wrapper .dataTables_length label {
        display: flex;
        align-items: center;
        gap: 0.3rem;
        margin: 0;
        white-space: nowrap;
    }

    #tablePendaftar_wrapper .dataTables_filter input {
        width: 150px;
        max-width: 100%;
        margin-left: 0;
    }

    #tablePendaftar_wrapper .dataTables_length select { width: auto; }

    #tablePendaftar_wrapper .dt-buttons {
        display: flex;
        flex-wrap: wrap;
        gap: 0.25rem;
    }

    #tablePendaftar_wrapper .dt-buttons .btn { margin: 0; }

    #tablePendaftar_wrapper .dataTables_info { white-space: normal; }

    #tablePendaftar_wrapper .dataTables_paginate ul.pagination {
        margin: 0;
        flex-wrap: wrap;
    }

    @media (max-width: 991.98px) {
        #tablePendaftar .pendaftar-col-no,
        #tablePendaftar .pendaftar-col-jk {
            display: none !important;
        }

        #tablePendaftar .pendaftar-col-reg { width: 100px; }
        #tablePendaftar .pendaftar-col-aksi { width: 120px; }
    }

    @media (max-width: 767.98px) {
        #tablePendaftar thead th,
        #tablePendaftar tbody td {
            padding-left: 0.25rem;
            padding-right: 0.25rem;
        }

        #tablePendaftar .pendaftar-col-status { width: 68px; }
        #tablePendaftar .pendaftar-col-aksi { width: 108px; }
    }

    @media (max-width: 575.98px) {
        #tablePendaftar .pendaftar-col-reg,
        #tablePendaftar .pendaftar-col-status {
            display: none !important;
        }

        #tablePendaftar .pendaftar-col-check { width: 30px; }
        #tablePendaftar .pendaftar-col-expand { width: 32px; }
        #tablePendaftar .pendaftar-col-aksi { width: 98px; }

        #tablePendaftar_wrapper .dataTables_filter input { width: 130px; }

        .pendaftar-detail-grid {
            grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
        }
    }
</style>

<?php
function render_pendaftar_modal_fields(): void
{
    ?>
    <h6 class="font-weight-bold text-primary mb-3">A. Identitas Calon Peserta Didik</h6>
    <div class="form-row">
        <div class="form-group col-md-6">
            <label>Nama Lengkap *</label>
            <input type="text" name="nama_lengkap" class="form-control" pattern="^[A-Za-z\s'.,-]*$" required>
        </div>
        <div class="form-group col-md-3">
            <label>NIK *</label>
            <input type="text" name="nik" class="form-control" inputmode="numeric" pattern="[0-9]*" required>
        </div>
        <div class="form-group col-md-3">
            <label>No Kartu Keluarga *</label>
            <input type="text" name="kk" class="form-control" inputmode="numeric" pattern="[0-9]*" required>
        </div>
    </div>
    <div class="form-row">
        <div class="form-group col-md-4">
            <label>Jenis Kelamin *</label>
            <select name="jenis_kelamin" class="form-control" required>
                <option value="">-- Pilih --</option>
                <option value="Laki-laki">Laki-laki</option>
                <option value="Perempuan">Perempuan</option>
            </select>
        </div>
        <div class="form-group col-md-4">
            <label>Tempat Lahir *</label>
            <input type="text" name="tempat_lahir" class="form-control" required>
        </div>
        <div class="form-group col-md-4">
            <label>Tanggal Lahir *</label>
            <input type="date" name="tanggal_lahir" class="form-control" required>
        </div>
    </div>
    <div class="form-group">
        <label>Alamat Lengkap *</label>
        <textarea name="alamat" class="form-control" rows="2" required></textarea>
    </div>
    <div class="form-row">
        <div class="form-group col-md-4">
            <label>Status Dalam Keluarga *</label>
            <input type="text" name="status_keluarga" class="form-control" required>
        </div>
        <div class="form-group col-md-4">
            <label>Anak Ke *</label>
            <input type="number" name="anak_ke" class="form-control" min="1" required>
        </div>
        <div class="form-group col-md-4">
            <label>Jumlah Saudara *</label>
            <input type="number" name="jumlah_saudara" class="form-control" min="0" required>
        </div>
    </div>
    <div class="form-group">
        <label>Asal TK / RA *</label>
        <input type="text" name="asal_tk" class="form-control" required>
    </div>

    <hr>
    <h6 class="font-weight-bold text-primary mb-3">B. Identitas Orang Tua / Wali</h6>
    <div class="form-row">
        <div class="form-group col-md-6">
            <label>Nama Ayah *</label>
            <input type="text" name="nama_ayah" class="form-control" pattern="^[A-Za-z\s'.,-]*$" required>
        </div>
        <div class="form-group col-md-6">
            <label>Nama Ibu *</label>
            <input type="text" name="nama_ibu" class="form-control" pattern="^[A-Za-z\s'.,-]*$" required>
        </div>
    </div>
    <div class="form-row">
        <div class="form-group col-md-4">
            <label>Pekerjaan Ayah *</label>
            <input type="text" name="pekerjaan_ayah" class="form-control" required>
        </div>
        <div class="form-group col-md-4">
            <label>Pekerjaan Ibu *</label>
            <input type="text" name="pekerjaan_ibu" class="form-control" required>
        </div>
        <div class="form-group col-md-4">
            <label>Nama Wali *</label>
            <input type="text" name="nama_wali" class="form-control" pattern="^[A-Za-z\s'.,-]*$" required>
        </div>
    </div>
    <div class="form-row">
        <div class="form-group col-md-4">
            <label>Pekerjaan Wali *</label>
            <input type="text" name="pekerjaan_wali" class="form-control" required>
        </div>
        <div class="form-group col-md-4">
            <label>Email Aktif</label>
            <input type="email" name="email" class="form-control">
        </div>
        <div class="form-group col-md-4">
            <label>No HP *</label>
            <input type="text" name="hp" class="form-control" inputmode="numeric" pattern="[0-9]*" required>
        </div>
    </div>

    <hr>
    <h6 class="font-weight-bold text-primary mb-3">C. Informasi Program Bantuan</h6>
    <div class="form-row">
        <div class="form-group col-md-6">
            <div class="form-check">
                <input class="form-check-input" type="checkbox" name="kip" value="Ya">
                <label class="form-check-label">Memiliki KIP</label>
            </div>
        </div>
        <div class="form-group col-md-6">
            <div class="form-check">
                <input class="form-check-input" type="checkbox" name="pkh" value="Ya">
                <label class="form-check-label">Terdaftar Program PKH</label>
            </div>
        </div>
    </div>
    <?php
}
?>

<div class="modal fade" id="modalTambahPendaftar" tabindex="-1" role="dialog" aria-labelledby="modalTambahPendaftarLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl" role="document">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title" id="modalTambahPendaftarLabel">Tambah Pendaftar</h5>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <form method="post">
                <div class="modal-body">
                    <input type="hidden" name="aksi" value="tambah">
                    <?php render_pendaftar_modal_fields(); ?>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary">Simpan Pendaftar</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="modalEditPendaftar" tabindex="-1" role="dialog" aria-labelledby="modalEditPendaftarLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl" role="document">
        <div class="modal-content">
            <div class="modal-header bg-warning text-white">
                <h5 class="modal-title" id="modalEditPendaftarLabel">Edit Pendaftar</h5>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <form method="post" id="formEditPendaftar">
                <div class="modal-body">
                    <input type="hidden" name="aksi" value="edit">
                    <input type="hidden" name="id" value="">
                    <?php render_pendaftar_modal_fields(); ?>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-warning">Simpan Perubahan</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- handlers dipindah ke footer agar berjalan setelah jQuery & plugin dimuat -->
