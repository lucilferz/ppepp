<?php
/**
 * Controller: Laporan Eksekutif PPEPP
 * Platform PPEPP Fakultas — Ringkasan & Matriks Komprehensif 5 Tahap per Project
 */

class LaporanController extends Controller
{
  private Laporan $model;
  private PpeppProject $projectModel;

  public function __construct()
  {
    parent::__construct();
    $this->model = new Laporan();
    $this->projectModel = new PpeppProject();
  }

  // ============================================================
  // HALAMAN UTAMA LAPORAN PPEPP PER PROJECT
  // ============================================================
  public function index(): void
  {
    $this->requireAuth();
    $user = $this->currentUser();
    $flash = $this->getFlash();

    $projects = $this->projectModel->findByUser($user['id']);

    $selectedProjectId = (int) $this->get('project_id', 0);
    if ($selectedProjectId <= 0 && !empty($projects)) {
      $selectedProjectId = (int) $projects[0]['id'];
    }

    $reportData = null;
    if ($selectedProjectId > 0) {
      $reportData = $this->model->getProjectReport($selectedProjectId, $user['id']);
    }

    $this->render('laporan/index', compact('user', 'projects', 'selectedProjectId', 'reportData', 'flash'));
  }

  // ============================================================
  // HALAMAN CETAK / PDF PRINT-READY DENGAN TCPDF
  // ============================================================
  public function cetak(): void
  {
    $this->requireAuth();
    $user = $this->currentUser();

    $projectId = (int) $this->get('project_id', 0);
    $projects = $this->projectModel->findByUser($user['id']);

    if ($projectId <= 0 && !empty($projects)) {
      $projectId = (int) $projects[0]['id'];
    }

    $reportData = $this->model->getProjectReport($projectId, $user['id']);
    if (!$reportData) {
      $this->flash('error', 'Data laporan project tidak ditemukan.');
      $this->redirect('/laporan');
      return;
    }

    $format = strtolower(trim((string) $this->get('format', 'pdf')));
    if ($format === 'html') {
      $this->render('laporan/cetak', compact('user', 'reportData'));
      return;
    }

    $this->generateTcpdf($reportData);
  }

  /**
   * Generate PDF laporan PPEPP (landscape A4) memakai TCPDF.
   * Seluruh tampilan ada di app/helpers/PPEPP_Report_PDF.php
   */
  private function generateTcpdf(array $reportData): void
  {
    $tcpdfPath = dirname(__DIR__, 2) . '/vendor/tcpdf/tcpdf.php';
    if (!file_exists($tcpdfPath)) {
      // Jika TCPDF tidak ditemukan, fallback ke tampilan HTML
      $user = $this->currentUser();
      $this->render('laporan/cetak', compact('user', 'reportData'));
      return;
    }
    require_once $tcpdfPath;
    require_once dirname(__DIR__) . '/helpers/PPEPP_Report_PDF.php';

    $proj = $reportData['project'] ?? [];
    $prodi = $reportData['prodi'] ?? [];
    $dekan = $reportData['dekan'] ?? [];
    $userCurr = $reportData['user'] ?? [];

    $namaProdi = !empty($prodi['nama']) ? $prodi['nama'] : 'Sistem Informasi';
    $jenjangProdi = !empty($prodi['jenjang']) ? $prodi['jenjang'] : 'S1';
    $kodeProdi = !empty($prodi['kode']) ? $prodi['kode'] : 'SI';

    // Tanpa nama/NPP palsu: kalau data belum diisi, tampil "(belum diisi)" agar ketahuan
    $pick = fn($v, $fallback = '') => (isset($v) && trim((string) $v) !== '') ? trim((string) $v) : $fallback;

    $taClean = preg_replace('/[^a-zA-Z0-9]/', '', $proj['ta_nama'] ?? '');
    $kodeDokumen = 'PPEPP-' . strtoupper($kodeProdi) . '-' . $taClean;
    $filename = 'Laporan_PPEPP_' . $kodeDokumen . '.pdf';

    $logoJpg = dirname(__DIR__, 2) . '/public/img/logo_univ.jpg';
    $logoPng = dirname(__DIR__, 2) . '/public/img/logo_univ.png';
    $logoSrc = file_exists($logoJpg) ? $logoJpg : (file_exists($logoPng) ? $logoPng : '');

    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https' : 'http';
    $verify = $protocol . '://' . $host . BASE_URL . '/laporan?project_id=' . (int) ($proj['id'] ?? 0);

    $signers = [
      ['role' => 'Ketua Gugus Penjaminan Mutu', 'name' => $pick($userCurr['nama_lengkap'] ?? '', '(belum diisi)'), 'nip' => $pick($userCurr['username'] ?? ''), 'url' => $verify . '&signer=gpm'],
      ['role' => 'Ketua Program Studi', 'name' => $pick($prodi['kaprodi_nama'] ?? '', '(belum diisi)'), 'nip' => $pick($prodi['kaprodi_nip'] ?? ''), 'url' => $verify . '&signer=kaprodi'],
      ['role' => 'Dekan Fakultas', 'name' => $pick($dekan['nama_lengkap'] ?? '', '(belum diisi)'), 'nip' => $pick($dekan['username'] ?? ''), 'url' => $verify . '&signer=dekan'],
    ];

    $pdf = new PPEPP_Report_PDF('L', 'mm', 'A4', true, 'UTF-8', false);
    $pdf->docCode = $kodeDokumen;
    $pdf->namaProdi = $namaProdi;
    $pdf->jenjang = $jenjangProdi;
    $pdf->namaFakultas = 'Fakultas Ilmu Komputer';
    $pdf->logoPath = $logoSrc;
    $pdf->tanggalCetak = date('d/m/Y H:i');

    $pdf->SetCreator('Sistem PPEPP');
    $pdf->SetAuthor('Universitas Katolik Soegijapranata');
    $pdf->SetTitle('Laporan Siklus PPEPP - ' . ($proj['judul'] ?? 'PPEPP'));
    $pdf->setPrintHeader(true);
    $pdf->setPrintFooter(true);
    $pdf->SetMargins(12, 20, 12);
    $pdf->SetHeaderMargin(6);
    $pdf->SetFooterMargin(10);
    $pdf->SetAutoPageBreak(true, 14);
    $pdf->SetFont('helvetica', '', 8.5);

    $pdf->build($reportData, $signers);

    if (ob_get_length()) {
      ob_end_clean();
    }
    $dest = (isset($_GET['download']) && $_GET['download'] == '1') ? 'D' : 'I';
    $pdf->Output($filename, $dest);
    exit;
  }

  // ============================================================
  // EXPORT CSV / EXCEL MATRIX
  // ============================================================
  public function exportCsv(): void
  {
    $this->requireAuth();
    $user = $this->currentUser();

    $projectId = (int) $this->get('project_id', 0);
    $reportData = $this->model->getProjectReport($projectId, $user['id']);

    if (!$reportData) {
      $this->redirect('/laporan');
      return;
    }

    $filename = 'Laporan_Matriks_PPEPP_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $reportData['project']['ta_nama']) . '.csv';

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $out = fopen('php://output', 'w');
    // UTF-8 BOM for Excel
    fputs($out, "\xEF\xBB\xBF");

    // Title
    fputcsv($out, ['LAPORAN MATRIKS SIKLUS PPEPP FAKULTAS']);
    fputcsv($out, ['Project', $reportData['project']['judul']]);
    fputcsv($out, ['Tahun Ajaran', $reportData['project']['ta_nama'] . ' (' . ucfirst($reportData['project']['semester'] ?? '') . ')']);
    fputcsv($out, ['Tanggal Unduh', date('d/m/Y H:i')]);
    fputcsv($out, []);

    // Headers
    fputcsv($out, [
      'No',
      'Kode Standar',
      'Nama Kriteria Standar',
      '[P] Aturan / Dasar Hukum',
      '[P] Target Standar Awal',
      '[P] Indikator Ketercapaian',
      '[P] Status Pelaksanaan',
      '[P] Catatan Bukti Realisasi',
      '[E] Status Capaian Evaluasi',
      '[E] Analisis Evaluasi Mutu',
      '[P] Akar Masalah (Jika Belum Tercapai)',
      '[P] Rencana Tindak Lanjut (RTL)',
      '[P] PIC & Target Waktu RTL',
      '[P] Target Standar Baru (Peningkatan)',
      '[P] Indikator Baru (Peningkatan)',
      '[P] Program / Strategi Baru',
    ]);

    foreach ($reportData['matrix'] as $i => $m) {
      fputcsv($out, [
        $i + 1,
        $m['kriteria_kode'],
        $m['kriteria_nama'],
        $m['p1_aturan'],
        $m['p1_target'],
        $m['p1_indikator'],
        strtoupper($m['p2_status']),
        $m['p2_catatan'],
        strtoupper(str_replace('_', ' ', $m['e_status'])),
        $m['e_evaluasi'],
        $m['p4_akar_masalah'],
        $m['p4_rtl'],
        ($m['p4_pic'] ? $m['p4_pic'] . ' / ' . $m['p4_waktu'] : ''),
        $m['p5_target_baru'],
        $m['p5_indikator_baru'],
        $m['p5_strategi_baru'],
      ]);
    }

    fclose($out);
    exit;
  }
}