<?php
/**
 * PPEPP_Report_PDF
 * Laporan Siklus SPMI PPEPP — Universitas Katolik Soegijapranata
 * Landscape A4. Semua tampilan (cover, ringkasan, BAB I-V, pengesahan) ada di class ini,
 * sehingga LaporanController cukup memanggil $pdf->build($reportData, $signers).
 */

if (!class_exists('PPEPP_Report_PDF') && class_exists('TCPDF')) {
    class PPEPP_Report_PDF extends TCPDF
    {
        public string $docCode = '';
        public string $namaProdi = '';
        public string $jenjang = '';
        public string $namaFakultas = '';
        public string $logoPath = '';
        public string $tanggalCetak = '';

        // Palet warna (satu aksen biru tua + warna status yang lembut)
        private const NAVY = '#1F3A5F';
        private const BLUE_LT = '#E8EEF6';
        private const ZEBRA = '#F6F8FB';
        private const LINE = '#B8C2CF';
        private const GREEN = ['#E3F3E7', '#1B6B34'];
        private const AMBER = ['#FFF3D6', '#8A5A00'];
        private const RED = ['#FBE4E4', '#A12626'];
        private const GRAY = ['#ECEFF3', '#4A5563'];

        public function __construct($orientation = 'L', $unit = 'mm', $format = 'A4', $unicode = true, $encoding = 'UTF-8', $diskcache = false, $pdfa = false)
        {
            parent::__construct($orientation, $unit, $format, $unicode, $encoding, $diskcache, $pdfa);
            $this->tcpdflink = false;
        }

        // ------------------------------------------------------------------
        // HEADER & FOOTER
        // ------------------------------------------------------------------
        public function Header(): void
        {
            if ($this->page <= 1)
                return;               // cover tanpa header
            $y = 7;
            if ($this->logoPath !== '') {
                $this->Image($this->logoPath, 12, $y - 1, 8);
            }
            $this->SetXY(22, $y);
            $this->SetFont('helvetica', 'B', 8);
            $this->SetTextColor(31, 58, 95);
            $this->Cell(170, 4, 'LAPORAN SIKLUS SPMI PPEPP  |  PROGRAM STUDI ' . strtoupper($this->namaProdi), 0, 0, 'L');
            $this->SetFont('helvetica', '', 8);
            $this->SetTextColor(90, 90, 90);
            $this->Cell(93, 4, $this->docCode, 0, 1, 'R');
            $this->SetXY(22, $y + 4);
            $this->SetFont('helvetica', '', 7);
            $this->Cell(170, 3.5, 'Universitas Katolik Soegijapranata  -  ' . $this->namaFakultas, 0, 0, 'L');
            $this->SetDrawColor(31, 58, 95);
            $this->SetLineWidth(0.5);
            $this->Line(12, 15.5, 285, 15.5);
        }

        public function Footer(): void
        {
            $this->SetY(-10);
            $this->SetDrawColor(184, 194, 207);
            $this->SetLineWidth(0.2);
            $this->Line(12, $this->GetY() - 1, 285, $this->GetY() - 1);
            $this->SetFont('helvetica', '', 7);
            $this->SetTextColor(110, 110, 110);
            $this->Cell(180, 4, 'Dicetak dari Sistem PPEPP pada ' . $this->tanggalCetak, 0, 0, 'L');
            $this->Cell(93, 4, 'Halaman ' . $this->getAliasNumPage() . ' dari ' . $this->getAliasNbPages(), 0, 0, 'R');
        }

        // ------------------------------------------------------------------
        // HELPER KECIL
        // ------------------------------------------------------------------
        private function e($v): string
        {
            return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        }

        /** teks panjang -> aman HTML + baris baru; kosong -> tanda strip abu-abu */
        private function txt($v, string $empty = '-'): string
        {
            $v = trim((string) $v);
            if ($v === '' || $v === '—') {
                return '<span style="color:#9AA3AF;">' . $empty . '</span>';
            }
            return nl2br($this->e($v));
        }

        /** sel status berwarna: [bgcolor, textcolor] */
        private function statusCell(string $label, array $c, string $width): string
        {
            return '<td width="' . $width . '" align="center" bgcolor="' . $c[0] . '" style="color:' . $c[1] . ';"><b>' . $label . '</b></td>';
        }

        private function tglIndo(?int $ts = null): string
        {
            $bln = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
            $ts = $ts ?? time();
            return date('j', $ts) . ' ' . $bln[(int) date('n', $ts) - 1] . ' ' . date('Y', $ts);
        }

        private function barTitle(string $judul, string $deskripsi): string
        {
            return '<table cellpadding="5" cellspacing="0" width="100%"><tr><td bgcolor="' . self::NAVY . '" style="color:#FFFFFF;font-size:11pt;"><b>' . $judul . '</b></td></tr></table>'
                . ($deskripsi !== '' ? '<table cellpadding="4" cellspacing="0" width="100%"><tr><td style="color:#4A5563;font-size:8pt;">' . $deskripsi . '</td></tr></table>' : '');
        }

        private function tableHead(array $cols): string
        {
            $h = '<tr>';
            foreach ($cols as [$w, $label]) {
                $h .= '<th width="' . $w . '" align="center" bgcolor="' . self::BLUE_LT . '" style="color:' . self::NAVY . ';font-size:8pt;"><b>' . $label . '</b></th>';
            }
            return $h . '</tr>';
        }

        private function tableOpen(): string
        {
            return '<table border="0.4" bordercolor="' . self::LINE . '" cellpadding="4" cellspacing="0" width="100%" style="font-size:8.5pt;line-height:1.25;">';
        }

        private function kodeCell(array $m, string $w): string
        {
            $tag = !empty($m['is_turunan']) ? '<br><span style="color:#1D4ED8;font-size:6.5pt;">Standar Turunan</span>' : '';
            return '<td width="' . $w . '"><b>' . $this->e($m['kriteria_kode']) . '</b>' . $tag . '</td>';
        }

        private function groupRow(int $colspan, string $nama): string
        {
            return '<tr nobr="true"><td colspan="' . $colspan . '" bgcolor="#DCE5F0" style="color:' . self::NAVY . ';"><b>Kriteria: ' . $this->e($nama) . '</b></td></tr>';
        }

        private function emptyBox(string $pesan): string
        {
            return '<table cellpadding="8" width="100%" border="0.4" bordercolor="' . self::LINE . '"><tr><td bgcolor="' . self::GRAY[0] . '" align="center" style="color:#4A5563;">' . $pesan . '</td></tr></table>';
        }

        // ------------------------------------------------------------------
        // ENTRY POINT
        // ------------------------------------------------------------------
        /**
         * @param array $d        hasil Laporan::getProjectReport()
         * @param array $signers  [['role'=>..,'name'=>..,'nip'=>..,'url'=>..], ...]
         */
        public function build(array $d, array $signers): void
        {
            $matrix = $d['matrix'] ?? [];
            $this->halamanSampul($d, $matrix);
            $this->bab1($matrix);
            $this->bab2($matrix);
            $this->bab3($matrix);
            $this->bab4($matrix);
            $this->bab5($matrix);
            $this->halamanPengesahan($signers);
        }

        // ------------------------------------------------------------------
        // HALAMAN 1: SAMPUL + RINGKASAN
        // ------------------------------------------------------------------
        private function halamanSampul(array $d, array $matrix): void
        {
            $proj = $d['project'] ?? [];
            $pen = $d['penetapan'] ?? [];
            $stats = $d['stats'] ?? [];
            $n = count($matrix);

            $this->AddPage();

            // --- kop surat ---
            $kop = '<table cellpadding="0" cellspacing="0" width="100%"><tr>';
            $kop .= '<td width="12%" align="center">' . ($this->logoPath !== '' ? '<img src="' . $this->logoPath . '" width="46" />' : '') . '</td>';
            $kop .= '<td width="88%" align="left">'
                . '<span style="font-size:15pt;color:' . self::NAVY . ';"><b>UNIVERSITAS KATOLIK SOEGIJAPRANATA</b></span><br>'
                . '<span style="font-size:11pt;"><b>' . $this->e(strtoupper($this->namaFakultas)) . '</b></span><br>'
                . '<span style="font-size:9.5pt;color:#4A5563;">Program Studi ' . $this->e($this->namaProdi) . ' (' . $this->e($this->jenjang) . ')</span>'
                . '</td></tr></table>';
            $this->writeHTML($kop, true, false, true, false, '');
            $this->SetDrawColor(31, 58, 95);
            $this->SetLineWidth(0.8);
            $this->Line(12, $this->GetY(), 285, $this->GetY());
            $this->Ln(3);

            // --- judul ---
            $judul = '<table cellpadding="7" cellspacing="0" width="100%"><tr><td bgcolor="' . self::NAVY . '" align="center" style="color:#FFFFFF;">'
                . '<span style="font-size:15pt;"><b>LAPORAN SIKLUS PENJAMINAN MUTU INTERNAL (PPEPP)</b></span><br>'
                . '<span style="font-size:9.5pt;">Tahun Akademik ' . $this->e($proj['ta_nama'] ?? '-') . '</span>'
                . '</td></tr></table>';
            $this->writeHTML($judul, true, false, true, false, '');
            $this->Ln(1);

            // --- identitas dokumen ---
            $sem = trim((string) ($proj['semester'] ?? ''));
            $row = function (string $k, string $v): string {
                return '<tr><td width="36%" bgcolor="' . self::BLUE_LT . '"><b>' . $k . '</b></td><td width="64%">' . $v . '</td></tr>';
            };
            $left = $this->tableOpen() . $row('Proyek Siklus PPEPP', '<b>' . $this->e($proj['judul'] ?? '-') . '</b>')
                . $row('Dokumen Acuan Penetapan', $this->e($pen['judul'] ?? '-')) . '</table>';
            $right = $this->tableOpen() . $row('Tahun Akademik', $this->e($proj['ta_nama'] ?? '-') . ($sem !== '' ? ' (' . ucfirst($this->e($sem)) . ')' : ''))
                . $row('Kode Dokumen', $this->e($this->docCode)) . '</table>';
            $this->writeHTML('<table cellpadding="0" cellspacing="0" width="100%"><tr><td width="49%">' . $left . '</td><td width="2%"></td><td width="49%">' . $right . '</td></tr></table>', true, false, true, false, '');
            $this->Ln(1);

            // --- ringkasan eksekutif ---
            $pel = $stats['pelaksanaan'] ?? ['terlaksana' => 0, 'proses' => 0, 'belum' => 0];
            $ev = $stats['evaluasi'] ?? ['tercapai' => 0, 'sebagian' => 0, 'belum_tercapai' => 0];
            $pg = $stats['pengendalian'] ?? ['selesai' => 0, 'total_rtl' => 0];
            $pk = $stats['peningkatan'] ?? ['ditingkatkan' => 0, 'total' => 0];

            $pct = fn(int $a, int $b): int => $b > 0 ? (int) round($a / $b * 100) : 0;

            $cards = [
                ['1. PENETAPAN', (string) $n, 'standar ditetapkan', 100, 'Standar mutu dan indikator telah ditetapkan.'],
                ['2. PELAKSANAAN', $pel['terlaksana'] . '/' . $n, 'standar terlaksana', $pct($pel['terlaksana'], $n), 'Proses: ' . $pel['proses'] . '  |  Belum: ' . $pel['belum']],
                ['3. EVALUASI', $ev['tercapai'] . '/' . $n, 'standar tercapai', $pct($ev['tercapai'], $n), 'Sebagian: ' . $ev['sebagian'] . '  |  Belum: ' . $ev['belum_tercapai']],
                ['4. PENGENDALIAN', $pg['selesai'] . '/' . $pg['total_rtl'], 'RTL selesai', $pct($pg['selesai'], $pg['total_rtl']), $pg['total_rtl'] > 0 ? 'Standar perlu tindak lanjut: ' . $pg['total_rtl'] : 'Tidak ada standar yang perlu RTL'],
                ['5. PENINGKATAN', $pk['ditingkatkan'] . '/' . $pk['total'], 'standar ditingkatkan', $pct($pk['ditingkatkan'], $pk['total']), 'Dari standar yang telah tercapai.'],
            ];

            $h = '<table cellpadding="0" cellspacing="0" width="100%"><tr>';
            foreach ($cards as $i => [$title, $big, $cap, $p, $note]) {
                $bar = '<table cellpadding="0" cellspacing="0" width="100%"><tr>';
                if ($p >= 100)
                    $bar .= '<td width="100%" bgcolor="#2E7D4F"><font size="3">&nbsp;</font></td>';
                elseif ($p <= 0)
                    $bar .= '<td width="100%" bgcolor="#D5DBE3"><font size="3">&nbsp;</font></td>';
                else
                    $bar .= '<td width="' . $p . '%" bgcolor="#2E7D4F"><font size="3">&nbsp;</font></td><td width="' . (100 - $p) . '%" bgcolor="#D5DBE3"><font size="3">&nbsp;</font></td>';
                $bar .= '</tr></table>';

                $h .= '<td width="19.2%"><table border="0.4" bordercolor="' . self::LINE . '" cellpadding="4" cellspacing="0" width="100%">'
                    . '<tr><td bgcolor="' . self::BLUE_LT . '" align="center" style="color:' . self::NAVY . ';font-size:8pt;"><b>' . $title . '</b></td></tr>'
                    . '<tr><td align="center"><span style="font-size:19pt;color:' . self::NAVY . ';"><b>' . $big . '</b></span><br><span style="font-size:8pt;color:#4A5563;">' . $cap . '</span></td></tr>'
                    . '<tr><td align="center">' . $bar . '<span style="font-size:8pt;"><b>' . $p . '%</b></span></td></tr>'
                    . '<tr><td align="center" style="font-size:7pt;color:#4A5563;">' . $this->e($note) . '</td></tr>'
                    . '</table></td>';
                if ($i < 4)
                    $h .= '<td width="1%"></td>';
            }
            $h .= '</tr></table>';

            $this->writeHTML($this->barTitle('RINGKASAN KETERCAPAIAN SIKLUS PPEPP', ''), true, false, true, false, '');
            $this->writeHTML($h, true, false, true, false, '');
            $this->Ln(1);

            // --- isi laporan ---
            $isi = str_replace('cellpadding="4"', 'cellpadding="3"', $this->tableOpen());
            $isi .= '<tr><th width="100%" colspan="2" bgcolor="' . self::BLUE_LT . '" style="color:' . self::NAVY . ';"><b>ISI LAPORAN</b></th></tr>';
            $bab = [
                ['BAB I   - Penetapan', 'Pernyataan standar, indikator ketercapaian, dan dasar regulasi.'],
                ['BAB II  - Pelaksanaan', 'Status keterlaksanaan standar, realisasi angka, dan catatan bukti.'],
                ['BAB III - Evaluasi', 'Hasil aktual, status ketercapaian, dan analisis gap.'],
                ['BAB IV  - Pengendalian', 'Akar masalah dan Rencana Tindak Lanjut (RTL) untuk standar yang belum tercapai.'],
                ['BAB V   - Peningkatan', 'Target dan indikator baru untuk standar yang telah tercapai.'],
            ];
            foreach ($bab as $i => [$a, $b]) {
                $bg = $i % 2 ? ' bgcolor="' . self::ZEBRA . '"' : '';
                $isi .= '<tr' . $bg . '><td width="22%"><b>' . $a . '</b></td><td width="78%">' . $b . '</td></tr>';
            }
            $isi .= '</table>';
            $this->writeHTML($isi, true, false, true, false, '');
        }

        // ------------------------------------------------------------------
        // BAB I: PENETAPAN
        // ------------------------------------------------------------------
        private function bab1(array $matrix): void
        {
            $this->AddPage();
            $this->writeHTML($this->barTitle('BAB I. TAHAP PENETAPAN', 'Standar mutu yang ditetapkan, indikator ketercapaian, dan dasar regulasi yang menjadi acuan.'), true, false, true, false, '');

            $h = $this->tableOpen() . '<thead>' . $this->tableHead([['4%', 'No'], ['9%', 'Kode'], ['36%', 'Pernyataan Standar'], ['34%', 'Indikator Ketercapaian'], ['17%', 'Dasar Regulasi']]) . '</thead>';
            $last = null;
            $i = 0;
            foreach ($matrix as $m) {
                if ($m['kriteria_nama'] !== $last) {
                    $h .= $this->groupRow(5, $m['kriteria_nama']);
                    $last = $m['kriteria_nama'];
                    $i = 0;
                }
                $bg = $i++ % 2 ? ' bgcolor="' . self::ZEBRA . '"' : '';
                $aturan = (string) ($m['p1_aturan'] ?? '');
                if (stripos($aturan, 'tidak dicantumkan') !== false)
                    $aturan = '';
                $h .= '<tr nobr="true"' . $bg . '><td width="4%" align="center">' . $i . '</td>'
                    . $this->kodeCell($m, '9%')
                    . '<td width="36%">' . $this->txt($m['p1_target']) . '</td>'
                    . '<td width="34%">' . $this->txt($m['p1_indikator']) . '</td>'
                    . '<td width="17%">' . $this->txt($aturan) . '</td></tr>';
            }
            $h .= '</table>';
            $this->writeHTML($h, true, false, true, false, '');
        }

        // ------------------------------------------------------------------
        // BAB II: PELAKSANAAN
        // ------------------------------------------------------------------
        private function bab2(array $matrix): void
        {
            $this->AddPage();
            $this->writeHTML($this->barTitle('BAB II. TAHAP PELAKSANAAN', 'Status keterlaksanaan standar, realisasi angka (khusus standar turunan), serta catatan dan bukti pelaksanaan.'), true, false, true, false, '');

            $h = $this->tableOpen() . '<thead>' . $this->tableHead([['4%', 'No'], ['9%', 'Kode'], ['30%', 'Standar'], ['13%', 'Status'], ['12%', 'Realisasi Angka'], ['32%', 'Catatan Realisasi &amp; Bukti']]) . '</thead>';
            $last = null;
            $i = 0;
            foreach ($matrix as $m) {
                if ($m['kriteria_nama'] !== $last) {
                    $h .= $this->groupRow(6, $m['kriteria_nama']);
                    $last = $m['kriteria_nama'];
                    $i = 0;
                }
                $bg = $i++ % 2 ? ' bgcolor="' . self::ZEBRA . '"' : '';
                $st = $m['p2_status'] ?? 'belum';
                $cell = $st === 'terlaksana' ? $this->statusCell('Terlaksana', self::GREEN, '13%')
                    : ($st === 'proses' ? $this->statusCell('Proses', self::AMBER, '13%')
                        : $this->statusCell('Belum', self::RED, '13%'));
                $angka = trim((string) ($m['p2_capaian_angka'] ?? ''));
                $angkaTxt = !empty($m['is_turunan'])
                    ? ($angka !== '' ? '<b>' . $this->e($angka) . '</b>' : '<span style="color:#9AA3AF;">belum diisi</span>')
                    : '<span style="color:#9AA3AF;">kualitatif</span>';
                $h .= '<tr nobr="true"' . $bg . '><td width="4%" align="center">' . $i . '</td>'
                    . $this->kodeCell($m, '9%')
                    . '<td width="30%">' . $this->txt($m['p1_target']) . '</td>'
                    . $cell
                    . '<td width="12%" align="center">' . $angkaTxt . '</td>'
                    . '<td width="32%">' . $this->txt($m['p2_catatan'], 'Belum ada catatan') . '</td></tr>';
            }
            $h .= '</table>';
            $this->writeHTML($h, true, false, true, false, '');
        }

        // ------------------------------------------------------------------
        // BAB III: EVALUASI
        // ------------------------------------------------------------------
        private function bab3(array $matrix): void
        {
            $this->AddPage();
            $this->writeHTML($this->barTitle('BAB III. TAHAP EVALUASI', 'Hasil audit ketercapaian standar terhadap target, hasil aktual pelaksanaan, dan analisis gap mutu.'), true, false, true, false, '');

            $h = $this->tableOpen() . '<thead>' . $this->tableHead([['4%', 'No'], ['9%', 'Kode'], ['26%', 'Target Standar'], ['12%', 'Status'], ['23%', 'Hasil Aktual'], ['26%', 'Analisis Evaluasi &amp; Gap']]) . '</thead>';
            $last = null;
            $i = 0;
            foreach ($matrix as $m) {
                if ($m['kriteria_nama'] !== $last) {
                    $h .= $this->groupRow(6, $m['kriteria_nama']);
                    $last = $m['kriteria_nama'];
                    $i = 0;
                }
                $bg = $i++ % 2 ? ' bgcolor="' . self::ZEBRA . '"' : '';
                $st = $m['e_status'] ?? 'belum_tercapai';
                $cell = $st === 'tercapai' ? $this->statusCell('Tercapai', self::GREEN, '12%')
                    : ($st === 'sebagian' ? $this->statusCell('Sebagian', self::AMBER, '12%')
                        : $this->statusCell('Belum Tercapai', self::RED, '12%'));
                $ana = $this->txt($m['e_evaluasi']);
                if (!empty($m['e_gap']))
                    $ana .= '<br><span style="color:#4A5563;"><i>Gap: ' . $this->e($m['e_gap']) . '</i></span>';
                $h .= '<tr nobr="true"' . $bg . '><td width="4%" align="center">' . $i . '</td>'
                    . $this->kodeCell($m, '9%')
                    . '<td width="26%">' . $this->txt($m['p1_target']) . '</td>'
                    . $cell
                    . '<td width="23%">' . $this->txt($m['e_hasil'], 'Belum diisi') . '</td>'
                    . '<td width="26%">' . $ana . '</td></tr>';
            }
            $h .= '</table>';
            $this->writeHTML($h, true, false, true, false, '');
        }

        // ------------------------------------------------------------------
        // BAB IV: PENGENDALIAN (hanya standar yang belum/sebagian tercapai)
        // ------------------------------------------------------------------
        private function bab4(array $matrix): void
        {
            $this->AddPage();
            $this->writeHTML($this->barTitle('BAB IV. TAHAP PENGENDALIAN', 'Akar masalah dan Rencana Tindak Lanjut (RTL) untuk standar yang belum atau baru sebagian tercapai pada tahap Evaluasi.'), true, false, true, false, '');

            $rows = array_values(array_filter($matrix, fn($m) => ($m['e_status'] ?? '') !== 'tercapai'));
            if (!$rows) {
                $this->writeHTML($this->emptyBox('Seluruh standar telah tercapai. Tidak ada standar yang memerlukan tindakan pengendalian.'), true, false, true, false, '');
                return;
            }

            $h = $this->tableOpen() . '<thead>' . $this->tableHead([['4%', 'No'], ['9%', 'Kode'], ['20%', 'Standar'], ['18%', 'Akar Masalah'], ['23%', 'Rencana Tindak Lanjut (RTL)'], ['10%', 'PIC'], ['8%', 'Target Waktu'], ['8%', 'Status']]) . '</thead>';
            foreach ($rows as $i => $m) {
                $bg = $i % 2 ? ' bgcolor="' . self::ZEBRA . '"' : '';
                $st = $m['p4_status'] ?? 'belum';
                $cell = $st === 'selesai' ? $this->statusCell('Selesai', self::GREEN, '8%')
                    : ($st === 'proses' ? $this->statusCell('Proses', self::AMBER, '8%')
                        : $this->statusCell('Belum', self::RED, '8%'));
                $rtl = $this->txt($m['p4_rtl'], 'Sedang dirumuskan');
                if (!empty($m['p4_koreksi_standar']))
                    $rtl .= '<br><span style="color:#4A5563;"><i>Koreksi standar: ' . $this->e($m['p4_koreksi_standar']) . '</i></span>';
                $h .= '<tr nobr="true"' . $bg . '><td width="4%" align="center">' . ($i + 1) . '</td>'
                    . $this->kodeCell($m, '9%')
                    . '<td width="20%">' . $this->txt($m['p1_target']) . '</td>'
                    . '<td width="18%">' . $this->txt($m['p4_akar_masalah'], 'Belum dianalisis') . '</td>'
                    . '<td width="23%">' . $rtl . '</td>'
                    . '<td width="10%">' . $this->txt($m['p4_pic']) . '</td>'
                    . '<td width="8%" align="center">' . $this->txt($m['p4_waktu']) . '</td>'
                    . $cell . '</tr>';
            }
            $h .= '</table>';
            $this->writeHTML($h, true, false, true, false, '');
        }

        // ------------------------------------------------------------------
        // BAB V: PENINGKATAN (hanya standar yang tercapai)
        // ------------------------------------------------------------------
        private function bab5(array $matrix): void
        {
            $this->AddPage();
            $this->writeHTML($this->barTitle('BAB V. TAHAP PENINGKATAN', 'Peningkatan standar (continuous improvement) untuk standar yang telah tercapai: target baru, indikator baru, dan strategi.'), true, false, true, false, '');

            $rows = array_values(array_filter($matrix, fn($m) => ($m['e_status'] ?? '') === 'tercapai'));
            if (!$rows) {
                $this->writeHTML($this->emptyBox('Belum ada standar yang tercapai penuh, sehingga belum ada standar yang ditingkatkan pada siklus ini.'), true, false, true, false, '');
                return;
            }

            $h = $this->tableOpen() . '<thead>' . $this->tableHead([['4%', 'No'], ['9%', 'Kode'], ['23%', 'Target Awal'], ['12%', 'Status'], ['27%', 'Target Baru &amp; Strategi'], ['25%', 'Indikator Baru &amp; Kenaikan']]) . '</thead>';
            foreach ($rows as $i => $m) {
                $bg = $i % 2 ? ' bgcolor="' . self::ZEBRA . '"' : '';
                $baru = trim((string) ($m['p5_target_baru'] ?? ''));
                $naik = $baru !== '';
                $cell = $naik ? $this->statusCell('Ditingkatkan', self::GREEN, '12%') : $this->statusCell('Dipertahankan', self::GRAY, '12%');
                $tb = $naik ? '<b>' . nl2br($this->e($baru)) . '</b>' : '<span style="color:#9AA3AF;">Belum ada target baru</span>';
                if (!empty($m['p5_strategi_baru']))
                    $tb .= '<br><span style="color:#4A5563;"><i>Strategi: ' . $this->e($m['p5_strategi_baru']) . '</i></span>';
                $ib = $this->txt($m['p5_indikator_baru']);
                if (!empty($m['p5_nilai_kenaikan']))
                    $ib .= '<br><b>Kenaikan:</b> ' . $this->e($m['p5_nilai_kenaikan']);
                $h .= '<tr nobr="true"' . $bg . '><td width="4%" align="center">' . ($i + 1) . '</td>'
                    . $this->kodeCell($m, '9%')
                    . '<td width="23%">' . $this->txt($m['p1_target']) . '</td>'
                    . $cell
                    . '<td width="27%">' . $tb . '</td>'
                    . '<td width="25%">' . $ib . '</td></tr>';
            }
            $h .= '</table>';
            $this->writeHTML($h, true, false, true, false, '');
        }

        // ------------------------------------------------------------------
        // HALAMAN PENGESAHAN (di akhir dokumen)
        // ------------------------------------------------------------------
        private function halamanPengesahan(array $signers): void
        {
            $this->AddPage();
            $this->writeHTML($this->barTitle('LEMBAR PENGESAHAN', 'Laporan Siklus PPEPP ini disusun dan disahkan oleh pihak berikut. Pindai QR-Code untuk membuka laporan pada Sistem PPEPP.'), true, false, true, false, '');
            $this->Ln(4);
            $this->writeHTML('<div align="right" style="font-size:9pt;">Semarang, ' . $this->tglIndo() . '</div>', true, false, true, false, '');
            $this->Ln(2);

            $style = ['border' => 0, 'padding' => 0, 'fgcolor' => [0, 0, 0], 'bgcolor' => false];
            $w = 273 / max(1, count($signers));
            $y0 = $this->GetY();
            foreach ($signers as $k => $s) {
                $x = 12 + $k * $w;
                $this->SetXY($x, $y0);
                $this->SetFont('helvetica', 'B', 9);
                $this->SetTextColor(31, 58, 95);
                $this->Cell($w, 6, $s['role'], 0, 2, 'C');
                $this->write2DBarcode($s['url'], 'QRCODE,M', $x + ($w - 26) / 2, $y0 + 9, 26, 26, $style, 'N');
                $this->SetXY($x, $y0 + 40);
                $this->SetTextColor(0, 0, 0);
                $this->SetFont('helvetica', 'B', 9);
                $this->MultiCell($w, 5, $s['name'], 0, 'C', false, 2, '', '', true, 0, false, true, 10, 'T');
                $this->SetFont('helvetica', '', 8);
                $this->SetTextColor(80, 80, 80);
                $this->SetXY($x, $y0 + 48);
                $this->Cell($w, 4, ($s['nip'] !== '' ? 'NPP. ' . $s['nip'] : ''), 0, 1, 'C');
            }
            $this->SetY($y0 + 62);
            $this->SetFont('helvetica', 'I', 7.5);
            $this->SetTextColor(100, 100, 100);
            $this->MultiCell(273, 4, 'Keterangan: QR-Code mengarahkan ke halaman laporan project ini pada Sistem PPEPP. Dokumen ini dihasilkan otomatis oleh sistem.', 0, 'L');
        }
    }
}