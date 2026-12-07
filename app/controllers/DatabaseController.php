<?php
/**
 * Controller: Database (Pengaturan & Pembersihan Database)
 * Platform PPEPP Fakultas
 * Hanya dapat diakses oleh Role: Kaprodi & Dekan
 */

class DatabaseController extends Controller
{
    /**
     * Daftar tabel transaksi/siklus PPEPP yang boleh dibersihkan
     */
    private const TRANSACTIONAL_TABLES = [
        'tugas_dokumen'          => 'Penugasan & Review Dokumen Dosen',
        'peningkatan_dokumen'    => 'Dokumen Pendukung Peningkatan',
        'peningkatan_detail'     => 'Detail Standar Peningkatan',
        'peningkatan'            => 'Tahap Peningkatan',
        'pengendalian_notulensi' => 'Notulensi Rapat Pengendalian',
        'pengendalian_detail'    => 'Detail RTL Pengendalian',
        'pengendalian'           => 'Tahap Pengendalian',
        'evaluasi_dokumen'       => 'Dokumen Pendukung Evaluasi',
        'evaluasi_detail'        => 'Detail Evaluasi per Kriteria',
        'evaluasi'               => 'Tahap Evaluasi',
        'pelaksanaan_bukti'      => 'Bukti Pelaksanaan Standar',
        'pelaksanaan_detail'     => 'Detail Keterlaksanaan Standar',
        'pelaksanaan'            => 'Tahap Pelaksanaan',
        'referensi'              => 'Dokumen Referensi & Analisis AI',
        'penetapan_detail'       => 'Detail Standar Penetapan',
        'penetapan'              => 'Tahap Penetapan',
        'ppepp_project'          => 'Project PPEPP (Tahun Ajaran)',
    ];

    /**
     * Daftar tabel master/sistem yang dilindungi
     */
    private const MASTER_TABLES = [
        'users'        => 'Akun Pengguna (Dosen, Kaprodi, Dekan)',
        'prodi'        => 'Data Program Studi',
        'kriteria'     => 'Master Kriteria Mutu (C1–C9)',
        'tahun_ajaran' => 'Master Tahun Ajaran',
    ];

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Halaman Utama Pengaturan Database
     */
    public function index(): void
    {
        $this->requireRole('kaprodi', 'dekan');

        $flash       = $this->getFlash();
        $currentUser = $this->currentUser();
        $db          = (new Model())->getDb();

        // Ambil status & jumlah baris setiap tabel
        $tableStats = $this->collectTableStats($db);

        $transactionalStats = [];
        $masterStats        = [];
        $totalTransactionalRows = 0;

        foreach (self::TRANSACTIONAL_TABLES as $name => $desc) {
            $stat = $tableStats[$name] ?? ['rows' => 0, 'size_bytes' => 0, 'exists' => false];
            $stat['name']        = $name;
            $stat['description'] = $desc;
            $transactionalStats[] = $stat;
            $totalTransactionalRows += $stat['rows'];
        }

        foreach (self::MASTER_TABLES as $name => $desc) {
            $stat = $tableStats[$name] ?? ['rows' => 0, 'size_bytes' => 0, 'exists' => false];
            $stat['name']        = $name;
            $stat['description'] = $desc;
            $masterStats[] = $stat;
        }

        // Ambil daftar project yang ada agar bisa dihapus satu per satu jika perlu
        $projects = $db->query(
            "SELECT p.id, p.judul, p.status, p.created_at,
                    ta.nama AS tahun_ajaran,
                    u.nama_lengkap AS pemilik
             FROM ppepp_project p
             LEFT JOIN tahun_ajaran ta ON ta.id = p.tahun_ajaran_id
             LEFT JOIN users u ON u.id = p.user_id
             ORDER BY p.id DESC"
        )->fetchAll();

        // Hitung file upload di public/uploads
        $uploadStats = $this->collectUploadStats();

        $this->render('admin/database', compact(
            'currentUser',
            'flash',
            'transactionalStats',
            'masterStats',
            'totalTransactionalRows',
            'projects',
            'uploadStats'
        ));
    }

    /**
     * Hapus semua data project & siklus PPEPP (Reset Data Demo)
     */
    public function clearProjects(): void
    {
        $this->requireRole('kaprodi', 'dekan');
        if (!$this->isPost()) {
            $this->redirect('/admin/database');
            return;
        }

        $confirm = strtoupper((string)$this->post('confirm_text', ''));
        if ($confirm !== 'HAPUS') {
            $this->flash('error', 'Konfirmasi gagal. Ketik kata "HAPUS" dengan benar untuk membersihkan semua data project.');
            $this->redirect('/admin/database');
            return;
        }

        $deleteUploads = $this->post('delete_uploads', '0') === '1';
        $db = (new Model())->getDb();

        try {
            $db->exec('SET FOREIGN_KEY_CHECKS = 0');
            $clearedCount = 0;

            foreach (array_keys(self::TRANSACTIONAL_TABLES) as $table) {
                if ($this->tableExists($db, $table)) {
                    $db->exec("TRUNCATE TABLE `{$table}`");
                    $clearedCount++;
                }
            }

            $db->exec('SET FOREIGN_KEY_CHECKS = 1');

            $deletedFiles = 0;
            if ($deleteUploads) {
                $deletedFiles = $this->clearUploadFiles();
            }

            $msg = "Berhasil membersihkan {$clearedCount} tabel data project & siklus PPEPP.";
            if ($deleteUploads) {
                $msg .= " {$deletedFiles} file upload ikut dihapus.";
            }
            $this->flash('success', $msg);
        } catch (\Throwable $e) {
            try {
                $db->exec('SET FOREIGN_KEY_CHECKS = 1');
            } catch (\Throwable $ignored) {}
            $this->flash('error', 'Gagal membersihkan database: ' . $e->getMessage());
        }

        $this->redirect('/admin/database');
    }

    /**
     * Hapus satu project tertentu beserta seluruh data turunannya
     */
    public function deleteProject(int $id): void
    {
        $this->requireRole('kaprodi', 'dekan');
        if (!$this->isPost()) {
            $this->redirect('/admin/database');
            return;
        }

        $db = (new Model())->getDb();
        $stmtProj = $db->prepare('SELECT * FROM ppepp_project WHERE id = ?');
        $stmtProj->execute([$id]);
        $project = $stmtProj->fetch();

        if (!$project) {
            $this->flash('error', 'Project tidak ditemukan.');
            $this->redirect('/admin/database');
            return;
        }

        $db->beginTransaction();
        try {
            // Hapus tugas dokumen terkait project
            $db->prepare('DELETE FROM tugas_dokumen WHERE project_id = ?')->execute([$id]);

            // Kumpulkan ID masing-masing tahap
            $penetapanIds    = $this->fetchIds($db, 'SELECT id FROM penetapan WHERE ppepp_project_id = ?', [$id]);
            $pelaksanaanIds  = $this->fetchIds($db, 'SELECT id FROM pelaksanaan WHERE ppepp_project_id = ?', [$id]);
            $evaluasiIds     = $this->fetchIds($db, 'SELECT id FROM evaluasi WHERE ppepp_project_id = ?', [$id]);
            $pengendalianIds = $this->fetchIds($db, 'SELECT id FROM pengendalian WHERE ppepp_project_id = ?', [$id]);
            $peningkatanIds  = $this->fetchIds($db, 'SELECT id FROM peningkatan WHERE ppepp_project_id = ?', [$id]);

            // Hapus dari hilir ke hulu
            $this->deleteByIds($db, 'peningkatan_dokumen', 'peningkatan_id', $peningkatanIds);
            $this->deleteByIds($db, 'peningkatan_detail', 'peningkatan_id', $peningkatanIds);
            $this->deleteByIds($db, 'peningkatan', 'id', $peningkatanIds);

            $this->deleteByIds($db, 'pengendalian_notulensi', 'pengendalian_id', $pengendalianIds);
            $this->deleteByIds($db, 'pengendalian_detail', 'pengendalian_id', $pengendalianIds);
            $this->deleteByIds($db, 'pengendalian', 'id', $pengendalianIds);

            $this->deleteByIds($db, 'evaluasi_dokumen', 'evaluasi_id', $evaluasiIds);
            $this->deleteByIds($db, 'evaluasi_detail', 'evaluasi_id', $evaluasiIds);
            $this->deleteByIds($db, 'evaluasi', 'id', $evaluasiIds);

            $this->deleteByIds($db, 'pelaksanaan_bukti', 'pelaksanaan_id', $pelaksanaanIds);
            $this->deleteByIds($db, 'pelaksanaan_detail', 'pelaksanaan_id', $pelaksanaanIds);
            $this->deleteByIds($db, 'pelaksanaan', 'id', $pelaksanaanIds);

            $this->deleteByIds($db, 'penetapan_detail', 'penetapan_id', $penetapanIds);
            $this->deleteByIds($db, 'penetapan', 'id', $penetapanIds);

            $db->prepare('DELETE FROM referensi WHERE ppepp_project_id = ?')->execute([$id]);
            $db->prepare('DELETE FROM ppepp_project WHERE id = ?')->execute([$id]);

            $db->commit();
            $this->flash('success', 'Project "' . $project['judul'] . '" beserta seluruh data tahapannya berhasil dihapus permanen.');
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $this->flash('error', 'Gagal menghapus project: ' . $e->getMessage());
        }

        $this->redirect('/admin/database');
    }

    /**
     * Kosongkan tabel-tabel transaksi tertentu yang dipilih
     */
    public function clearTables(): void
    {
        $this->requireRole('kaprodi', 'dekan');
        if (!$this->isPost()) {
            $this->redirect('/admin/database');
            return;
        }

        $confirm = strtoupper((string)$this->post('confirm_text', ''));
        if ($confirm !== 'HAPUS') {
            $this->flash('error', 'Konfirmasi gagal. Ketik kata "HAPUS" untuk mengosongkan tabel terpilih.');
            $this->redirect('/admin/database');
            return;
        }

        $selected = $this->post('tables', []);
        if (!is_array($selected) || empty($selected)) {
            $this->flash('error', 'Pilih minimal satu tabel untuk dikosongkan.');
            $this->redirect('/admin/database');
            return;
        }

        $allowed = array_keys(self::TRANSACTIONAL_TABLES);
        $validTables = array_values(array_intersect($selected, $allowed));

        if (empty($validTables)) {
            $this->flash('error', 'Tidak ada tabel valid yang dipilih.');
            $this->redirect('/admin/database');
            return;
        }

        $db = (new Model())->getDb();
        try {
            $db->exec('SET FOREIGN_KEY_CHECKS = 0');
            foreach ($validTables as $table) {
                if ($this->tableExists($db, $table)) {
                    $db->exec("TRUNCATE TABLE `{$table}`");
                }
            }
            $db->exec('SET FOREIGN_KEY_CHECKS = 1');

            $this->flash('success', 'Berhasil mengosongkan ' . count($validTables) . ' tabel: ' . implode(', ', $validTables) . '.');
        } catch (\Throwable $e) {
            try {
                $db->exec('SET FOREIGN_KEY_CHECKS = 1');
            } catch (\Throwable $ignored) {}
            $this->flash('error', 'Gagal mengosongkan tabel: ' . $e->getMessage());
        }

        $this->redirect('/admin/database');
    }

    /**
     * Download Backup SQL seluruh database
     */
    public function backup(): void
    {
        $this->requireRole('kaprodi', 'dekan');

        $db = (new Model())->getDb();
        $tables = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);

        $filename = 'ppepp_backup_' . date('Y-m-d_H-i-s') . '.sql';
        if (ob_get_length()) {
            ob_end_clean();
        }

        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Pragma: no-cache');
        header('Expires: 0');

        echo "-- ========================================================\n";
        echo "-- Backup Database SIPMI PPEPP (" . DB_NAME . ")\n";
        echo "-- Tanggal: " . date('Y-m-d H:i:s') . "\n";
        echo "-- ========================================================\n\n";
        echo "SET FOREIGN_KEY_CHECKS = 0;\n";
        echo "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\n\n";

        foreach ($tables as $table) {
            $createStmt = $db->query("SHOW CREATE TABLE `{$table}`")->fetch();
            $createSql  = $createStmt['Create Table'] ?? '';

            echo "-- --------------------------------------------------------\n";
            echo "-- Struktur tabel `{$table}`\n";
            echo "-- --------------------------------------------------------\n";
            echo "DROP TABLE IF EXISTS `{$table}`;\n";
            echo $createSql . ";\n\n";

            $rows = $db->query("SELECT * FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($rows)) {
                $columns = array_map(fn($col) => "`{$col}`", array_keys($rows[0]));
                $colList = implode(', ', $columns);

                echo "-- Data tabel `{$table}` (" . count($rows) . " baris)\n";
                foreach (array_chunk($rows, 100) as $chunk) {
                    $valueGroups = [];
                    foreach ($chunk as $row) {
                        $vals = [];
                        foreach ($row as $val) {
                            $vals[] = $val === null ? 'NULL' : $db->quote((string)$val);
                        }
                        $valueGroups[] = '(' . implode(', ', $vals) . ')';
                    }
                    echo "INSERT INTO `{$table}` ({$colList}) VALUES\n" . implode(",\n", $valueGroups) . ";\n";
                }
                echo "\n";
            }
        }

        echo "SET FOREIGN_KEY_CHECKS = 1;\n";
        exit;
    }

    /**
     * Kumpulkan statistik baris & ukuran untuk semua tabel di database
     */
    private function collectTableStats(PDO $db): array
    {
        $stats = [];
        try {
            $rows = $db->query('SHOW TABLE STATUS')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $name = $row['Name'];
                $count = (int)$db->query("SELECT COUNT(*) FROM `{$name}`")->fetchColumn();
                $stats[$name] = [
                    'rows'       => $count,
                    'size_bytes' => (int)($row['Data_length'] ?? 0) + (int)($row['Index_length'] ?? 0),
                    'exists'     => true,
                ];
            }
        } catch (\Throwable $e) {
            $tables = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
            foreach ($tables as $name) {
                $count = (int)$db->query("SELECT COUNT(*) FROM `{$name}`")->fetchColumn();
                $stats[$name] = [
                    'rows'       => $count,
                    'size_bytes' => 0,
                    'exists'     => true,
                ];
            }
        }
        return $stats;
    }

    private function tableExists(PDO $db, string $table): bool
    {
        $stmt = $db->prepare('SHOW TABLES LIKE ?');
        $stmt->execute([$table]);
        return (bool)$stmt->fetchColumn();
    }

    private function fetchIds(PDO $db, string $sql, array $params): array
    {
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    private function deleteByIds(PDO $db, string $table, string $column, array $ids): void
    {
        if (empty($ids)) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $db->prepare("DELETE FROM `{$table}` WHERE `{$column}` IN ({$placeholders})");
        $stmt->execute($ids);
    }

    /**
     * Hitung jumlah & total ukuran file di public/uploads
     */
    private function collectUploadStats(): array
    {
        $baseDir = BASE_PATH . '/public/uploads';
        $count   = 0;
        $bytes   = 0;

        if (is_dir($baseDir)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($baseDir, RecursiveDirectoryIterator::SKIP_DOTS)
            );
            foreach ($it as $file) {
                if ($file->isFile() && $file->getFilename() !== '.htaccess') {
                    $count++;
                    $bytes += $file->getSize();
                }
            }
        }

        return ['count' => $count, 'bytes' => $bytes];
    }

    /**
     * Hapus semua file upload di public/uploads (pertahankan .htaccess & folder)
     */
    private function clearUploadFiles(): int
    {
        $baseDir = BASE_PATH . '/public/uploads';
        $deleted = 0;

        if (!is_dir($baseDir)) {
            return 0;
        }

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($baseDir, RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($it as $file) {
            if ($file->isFile() && $file->getFilename() !== '.htaccess') {
                if (@unlink($file->getPathname())) {
                    $deleted++;
                }
            }
        }

        return $deleted;
    }
}
