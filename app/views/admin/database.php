<?php
$pageTitle   = 'Pengaturan & Pembersihan Database';
$breadcrumbs = [
  ['label' => 'Dashboard', 'url' => BASE_URL . '/dashboard'],
  ['label' => 'Halaman Admin', 'url' => BASE_URL . '/admin'],
  ['label' => 'Pengaturan Database'],
];

$formatBytes = static function (int $bytes): string {
  if ($bytes <= 0) return '0 B';
  $units = ['B', 'KB', 'MB', 'GB'];
  $i = 0;
  $val = (float)$bytes;
  while ($val >= 1024 && $i < count($units) - 1) {
    $val /= 1024;
    $i++;
  }
  return round($val, 1) . ' ' . $units[$i];
};

$totalDbSize = 0;
foreach ($transactionalStats as $t) { $totalDbSize += (int)$t['size_bytes']; }
foreach ($masterStats as $m) { $totalDbSize += (int)$m['size_bytes']; }
?>

<!-- Page Header -->
<div class="page-header">
  <div>
    <h2>Pengaturan &amp; Pembersihan Database</h2>
    <p class="page-desc">Kelola data demo/testing, hapus project PPEPP, atau unduh backup SQL sebelum maupun sesudah deploy ke website.</p>
  </div>
  <div class="page-actions">
    <a href="<?= BASE_URL ?>/admin/database/backup" class="btn btn-outline">
      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
        <path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/>
        <polyline points="7 10 12 15 17 10"/>
        <line x1="12" y1="15" x2="12" y2="3"/>
      </svg>
      Download Backup (.sql)
    </a>
    <a href="<?= BASE_URL ?>/admin" class="btn btn-ghost">
      &larr; Kembali ke Admin
    </a>
  </div>
</div>

<!-- Ringkasan Statistik -->
<div class="stats-grid mb-4" style="grid-template-columns:repeat(auto-fit, minmax(210px, 1fr));">
  <div class="stat-card">
    <div class="stat-icon blue">
      <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
        <ellipse cx="12" cy="5" rx="9" ry="3"/>
        <path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"/>
        <path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/>
      </svg>
    </div>
    <div class="stat-info">
      <div class="stat-value"><?= number_format($totalTransactionalRows) ?></div>
      <div class="stat-label">Baris Data Siklus PPEPP</div>
      <div class="stat-sub">Total ukuran DB: <?= $formatBytes($totalDbSize) ?></div>
    </div>
  </div>

  <div class="stat-card">
    <div class="stat-icon green">
      <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
        <path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/>
      </svg>
    </div>
    <div class="stat-info">
      <div class="stat-value"><?= count($projects) ?></div>
      <div class="stat-label">Project PPEPP Tersimpan</div>
      <div class="stat-sub">Siap dikelola / dibersihkan</div>
    </div>
  </div>

  <div class="stat-card">
    <div class="stat-icon amber">
      <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
        <path d="M13 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/>
        <polyline points="13 2 13 9 20 9"/>
      </svg>
    </div>
    <div class="stat-info">
      <div class="stat-value"><?= (int)$uploadStats['count'] ?></div>
      <div class="stat-label">File Upload di Server</div>
      <div class="stat-sub">Ukuran: <?= $formatBytes((int)$uploadStats['bytes']) ?></div>
    </div>
  </div>

  <div class="stat-card">
    <div class="stat-icon purple">
      <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
        <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
      </svg>
    </div>
    <div class="stat-info">
      <div class="stat-value"><?= count($masterStats) ?></div>
      <div class="stat-label">Tabel Master Terlindungi</div>
      <div class="stat-sub">Users, Prodi, Kriteria, Tahun Ajaran</div>
    </div>
  </div>
</div>

<!-- Zona Clear All Demo / Project Data -->
<div class="card mb-4" style="border:1px solid #fecaca;">
  <div class="card-header" style="background:#fef2f2;border-bottom:1px solid #fecaca;">
    <h3 class="card-title" style="color:#991b1b;">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
        <path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/>
        <line x1="12" y1="9" x2="12" y2="13"/>
        <line x1="12" y1="17" x2="12.01" y2="17"/>
      </svg>
      Reset / Clear Semua Data Project (Mode Demo)
    </h3>
    <span class="badge badge-danger">Tindakan Permanen</span>
  </div>
  <form action="<?= BASE_URL ?>/admin/database/clear-projects" method="POST" onsubmit="return confirmClearAll(this);">
    <div class="card-body">
      <p style="font-size:13.5px;color:var(--text-main);line-height:1.6;margin-bottom:12px;">
        Fitur ini akan mengosongkan seluruh data transaksi dan siklus PPEPP (<strong>Project PPEPP, Penetapan, Pelaksanaan, Evaluasi, Pengendalian, Peningkatan, Referensi, dan Tugas Dokumen</strong>).
      </p>
      <div class="alert alert-info" style="margin-bottom:16px;">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/>
        </svg>
        <div>
          <strong>Data Master Aman:</strong> Akun pengguna (<code>users</code>), Program Studi (<code>prodi</code>), Kriteria Mutu (<code>kriteria</code>), dan Tahun Ajaran (<code>tahun_ajaran</code>) <strong>TIDAK akan dihapus</strong> sehingga Anda tetap bisa login dan langsung membuat project baru.
        </div>
      </div>

      <div style="display:flex;flex-direction:column;gap:14px;max-width:520px;">
        <label style="display:flex;align-items:center;gap:8px;font-size:13.5px;cursor:pointer;font-weight:500;">
          <input type="checkbox" name="delete_uploads" value="1" checked style="width:16px;height:16px;accent-color:#dc2626;">
          Hapus juga seluruh file upload dokumen/gambar di server (<code>public/uploads/</code>)
        </label>

        <div class="form-group" style="margin-bottom:0;">
          <label for="confirmAllInput" style="font-size:13px;font-weight:600;color:#991b1b;">
            Ketik <code>HAPUS</code> untuk mengonfirmasi pembersihan total:
          </label>
          <input type="text" id="confirmAllInput" name="confirm_text" class="form-control"
                 placeholder="Ketik HAPUS" autocomplete="off" required
                 style="max-width:260px;border-color:#fca5a5;">
        </div>
      </div>
    </div>
    <div class="card-footer" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;">
      <span style="font-size:12px;color:var(--text-muted);">
        Disarankan mengunduh backup (.sql) terlebih dahulu sebelum menghapus data.
      </span>
      <button type="submit" class="btn btn-danger">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <polyline points="3 6 5 6 21 6"/>
          <path d="M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2"/>
        </svg>
        Bersihkan Semua Data Project
      </button>
    </div>
  </form>
</div>

<!-- Daftar Project PPEPP (Hapus Per Project) -->
<div class="card mb-4">
  <div class="card-header">
    <h3 class="card-title">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
        <path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/>
      </svg>
      Daftar Project PPEPP (Hapus Per Project)
    </h3>
    <span class="badge badge-neutral"><?= count($projects) ?> Project</span>
  </div>
  <?php if (empty($projects)): ?>
    <div class="card-body">
      <div style="text-align:center;padding:24px;color:var(--text-muted);font-size:13.5px;">
        Belum ada project PPEPP di database. Database project saat ini bersih.
      </div>
    </div>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th style="width:50px;">ID</th>
            <th>Judul Project</th>
            <th>Tahun Ajaran</th>
            <th>Pemilik</th>
            <th>Status</th>
            <th>Dibuat</th>
            <th style="text-align:right;">Aksi</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($projects as $proj): ?>
          <tr>
            <td class="td-muted">#<?= (int)$proj['id'] ?></td>
            <td style="font-weight:600;color:var(--text-primary);"><?= htmlspecialchars($proj['judul']) ?></td>
            <td><?= htmlspecialchars($proj['tahun_ajaran'] ?? '-') ?></td>
            <td><?= htmlspecialchars($proj['pemilik'] ?? '-') ?></td>
            <td>
              <span class="badge <?= ($proj['status'] ?? '') === 'selesai' ? 'badge-success' : 'badge-info' ?>">
                <?= htmlspecialchars(ucfirst($proj['status'] ?? 'berjalan')) ?>
              </span>
            </td>
            <td class="td-muted" style="font-size:12px;"><?= htmlspecialchars($proj['created_at'] ?? '-') ?></td>
            <td style="text-align:right;">
              <form action="<?= BASE_URL ?>/admin/database/delete-project/<?= (int)$proj['id'] ?>" method="POST" style="display:inline;"
                    onsubmit="return confirm('Hapus PERMANEN project \'<?= htmlspecialchars(addslashes($proj['judul'])) ?>\' beserta seluruh data Penetapan, Pelaksanaan, Evaluasi, Pengendalian, dan Peningkatannya?');">
                <button type="submit" class="btn btn-sm btn-danger">Hapus Permanen</button>
              </form>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<!-- Grid: Tabel Transaksi (Selektif) & Tabel Master -->
<div class="grid-2" style="gap:24px;align-items:start;">
  <!-- Tabel Transaksi -->
  <div class="card">
    <div class="card-header">
      <h3 class="card-title">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <rect x="3" y="3" width="18" height="18" rx="2"/>
          <line x1="3" y1="9" x2="21" y2="9"/>
          <line x1="9" y1="21" x2="9" y2="9"/>
        </svg>
        Kosongkan Tabel Spesifik
      </h3>
      <label style="font-size:12px;cursor:pointer;display:flex;align-items:center;gap:6px;color:var(--text-muted);">
        <input type="checkbox" id="checkAllTables" onchange="toggleAllTables(this)"> Pilih Semua
      </label>
    </div>
    <form action="<?= BASE_URL ?>/admin/database/clear-tables" method="POST" onsubmit="return confirmClearSelected(this);">
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th style="width:36px;"></th>
              <th>Nama Tabel</th>
              <th style="text-align:right;">Baris</th>
              <th style="text-align:right;">Ukuran</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($transactionalStats as $t): ?>
            <tr>
              <td>
                <input type="checkbox" name="tables[]" value="<?= htmlspecialchars($t['name']) ?>" class="table-chk">
              </td>
              <td>
                <div style="font-weight:600;font-size:13px;font-family:monospace;"><?= htmlspecialchars($t['name']) ?></div>
                <div class="td-muted" style="font-size:11.5px;"><?= htmlspecialchars($t['description']) ?></div>
              </td>
              <td style="text-align:right;font-weight:600;">
                <span class="badge <?= $t['rows'] > 0 ? 'badge-info' : 'badge-neutral' ?>">
                  <?= number_format($t['rows']) ?>
                </span>
              </td>
              <td style="text-align:right;font-size:12px;" class="td-muted">
                <?= $formatBytes((int)$t['size_bytes']) ?>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="card-footer" style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;">
        <input type="text" name="confirm_text" class="form-control" placeholder="Ketik HAPUS" required
               autocomplete="off" style="max-width:150px;font-size:13px;">
        <button type="submit" class="btn btn-outline" style="color:#dc2626;border-color:#fca5a5;">
          Kosongkan Tabel Terpilih
        </button>
      </div>
    </form>
  </div>

  <!-- Tabel Master (Terlindungi) -->
  <div class="card">
    <div class="card-header">
      <h3 class="card-title">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
        </svg>
        Tabel Master &amp; Sistem (Dilindungi)
      </h3>
      <span class="badge badge-success">Aman</span>
    </div>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Nama Tabel</th>
            <th style="text-align:right;">Baris</th>
            <th style="text-align:right;">Status</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($masterStats as $m): ?>
          <tr>
            <td>
              <div style="font-weight:600;font-size:13px;font-family:monospace;"><?= htmlspecialchars($m['name']) ?></div>
              <div class="td-muted" style="font-size:11.5px;"><?= htmlspecialchars($m['description']) ?></div>
            </td>
            <td style="text-align:right;font-weight:600;"><?= number_format($m['rows']) ?></td>
            <td style="text-align:right;">
              <span class="badge badge-success">Dilindungi</span>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="card-body" style="font-size:12.5px;color:var(--text-muted);line-height:1.6;">
      Tabel di atas dikunci dari pembersihan otomatis agar konfigurasi akun login, program studi, dan master kriteria tidak hilang saat Anda mereset project demo.
    </div>
  </div>
</div>

<script>
function toggleAllTables(masterChk) {
  document.querySelectorAll('.table-chk').forEach(function(chk) {
    chk.checked = masterChk.checked;
  });
}

function confirmClearAll(form) {
  var val = (form.confirm_text.value || '').trim().toUpperCase();
  if (val !== 'HAPUS') {
    alert('Ketik kata "HAPUS" pada kolom konfirmasi terlebih dahulu.');
    return false;
  }
  return confirm('PERINGATAN: Semua project PPEPP dan data tahapannya akan dihapus permanen! Lanjutkan?');
}

function confirmClearSelected(form) {
  var checked = form.querySelectorAll('.table-chk:checked').length;
  if (checked === 0) {
    alert('Pilih minimal satu tabel untuk dikosongkan.');
    return false;
  }
  var val = (form.confirm_text.value || '').trim().toUpperCase();
  if (val !== 'HAPUS') {
    alert('Ketik kata "HAPUS" pada kolom konfirmasi terlebih dahulu.');
    return false;
  }
  return confirm('Kosongkan ' + checked + ' tabel yang dipilih secara permanen?');
}
</script>
